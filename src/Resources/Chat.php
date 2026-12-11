<?php

/**
 * Threads and streamed turns.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Eventium\Resources;

use Eventium\ApiException;
use Eventium\ArgumentException;
use Eventium\ChatStream;
use Eventium\Client;
use Eventium\Page;
use Eventium\Paths;
use Eventium\TransportException;

final class Chat extends Resource
{
    /**
     * The server's bound on message.content, measured from the handler.
     *
     * Content is TRIMMED and then length-checked, and empty is rejected.
     */
    public const MESSAGE_CONTENT_MAX = 10000;

    /**
     * GET /api/chat/threads.
     *
     * @return list<mixed>
     */
    public function listThreads(): array
    {
        return Page::items($this->client->request('GET', Paths::of('chat_threads')));
    }

    /**
     * POST /api/chat/threads.
     *
     * $clientThreadId is stored by the gateway as the thread's source_id,
     * so re-sending the same value returns the existing thread rather than
     * creating a second one -- which is what makes a retried create safe.
     * One is minted when omitted.
     *
     * An Idempotency-Key IS sent. The comment that stood here until
     * 2026-12-11 said the opposite -- "No Idempotency-Key is sent, matching
     * every other official SDK: the idempotency here is the gateway's, and
     * an operation that retries in one language and not another is a
     * portability trap" -- and it is replaced rather than deleted because a
     * false claim sitting beside corrected behaviour is worse than no
     * comment at all.
     *
     * The reasoning was coherent and its premise was false. Measured against
     * the deployed gateway on 2026-12-11:
     *
     *   POST /api/chat/threads, no Idempotency-Key -> 422 VALIDATION_FAILED,
     *       details.field = "Idempotency-Key", "Idempotency-Key is required."
     *   POST /api/chat/threads, with the header    -> 201, thread created
     *
     * So the header is not an optional optimisation this SDK was declining
     * on portability grounds; without it the operation cannot succeed at
     * all, in any language.
     *
     * The portability objection is RESOLVED rather than overridden. It was
     * that a key present in one language unlocks automatic POST retry there
     * and not elsewhere. Two things answer it: the key is minted once per
     * logical call and re-sent across retries, so a replay is deduplicated
     * server-side rather than applied twice; and a MINTED key deliberately
     * does not unlock automatic retry at all -- only a caller-supplied one
     * does (see Client::request). The retry asymmetry the comment warned
     * about is therefore not created by this change.
     */
    public function createThread(
        ?string $mode = null,
        ?string $clientThreadId = null,
        ?string $title = null,
        ?string $workspaceId = null,
        ?string $projectId = null,
        ?string $channelId = null,
        ?string $idempotencyKey = null,
    ): mixed {
        $mode ??= 'single';
        if (!in_array($mode, ['single', 'multi'], true)) {
            throw new ArgumentException(sprintf(
                'mode must be "single" or "multi", got "%s".',
                $mode,
            ));
        }
        if ($workspaceId !== null && $workspaceId !== '') {
            self::requireUuid($workspaceId, 'workspaceId');
        }

        $body = [
            // Pinned by the contract and deliberately NOT a caller argument:
            // letting callers set it would let them send a version this SDK
            // has not been tested against.
            'schema_version' => '1.0',
            'mode' => $mode,
            'client_thread_id' => ($clientThreadId !== null && $clientThreadId !== '')
                ? $clientThreadId
                : self::newClientThreadId(),
        ];
        foreach ([
            'title' => $title,
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'channel_id' => $channelId,
        ] as $key => $value) {
            if ($value !== null && $value !== '') {
                $body[$key] = $value;
            }
        }
        return $this->client->request(
            'POST',
            Paths::of('chat_threads'),
            [],
            $body,
            // Caller value wins; Client::request mints one when this is null,
            // which is what makes the operation reachable at all.
            $idempotencyKey,
        );
    }

    /**
     * The thread object from a createThread() response, either shape.
     *
     * UNWRAP THE ENVELOPE. POST /api/chat/threads answers
     * {"schema_version": "1.0", "thread": {...}}, measured on the live
     * gateway, while GET /api/chat/threads yields bare thread objects inside
     * `items`. Reading `['id']` off the top level of the 201 returns NULL
     * from a perfectly successful create -- which is exactly what the java
     * and kotlin SDKs did, handing back a null id on every success while
     * nothing failed and so nothing reported it.
     *
     * This defect was MASKED by the other one: the same call omitted the
     * contract-required Idempotency-Key and 422'd, so the response path was
     * never reached. You cannot find a parsing bug on a request that never
     * succeeds, which is why fixing the header revealed this.
     *
     * BOTH shapes are accepted rather than the enveloped one alone: the
     * contract declares NO schema for that 201, so it cannot adjudicate which
     * is canonical, and a client that understood only the envelope would
     * break on the flat form several fixtures already return.
     *
     * @return array<string, mixed>
     */
    public static function threadFrom(mixed $response): array
    {
        if (!is_array($response)) {
            return [];
        }
        $inner = $response['thread'] ?? null;
        if (is_array($inner)) {
            return $inner;
        }
        return $response;
    }

    /** The created thread's id, from either response shape, or ''. */
    public static function threadIdFrom(mixed $response): string
    {
        $thread = self::threadFrom($response);
        $id = $thread['id'] ?? $thread['thread_id'] ?? '';
        return is_string($id) ? $id : '';
    }

    /**
     * Opens a streamed turn with POST /api/chat/stream.
     *
     * The HTTP status is checked before this returns, so an authentication
     * or entitlement failure throws here rather than yielding an empty
     * stream. Close the returned stream when done.
     *
     * REWRITTEN 2026-12-11, because every release through 0.1.0 built a body
     * this operation rejects outright. The old body was ['message' => '<text>']
     * plus an optional thread_id; measured against the deployed gateway that
     * answers 422 VALIDATION_FAILED, "message must be an object.", and once
     * that is fixed it names each further missing field in turn. The real
     * required set is schema_version, thread_id, client_request_id, message
     * (an OBJECT whose id is a UUID) and mode. Note that message.id is NOT
     * surfaced at the top level of the published schema, so a reader of the
     * contract alone would not know to send it.
     *
     * $mode is a DIFFERENT closed enum from thread creation's single/multi:
     * auto, write or rule.
     *
     * $threadId is REQUIRED and has no default. It was optional through
     * 0.1.0, which made the one-argument call printed in this SDK's own
     * README construct a request that cannot succeed. Create a thread first
     * and stream against its id.
     *
     * When RESUMING with $lastEventId, pass the SAME $clientRequestId you
     * used for the original turn. An unknown value on reconnect makes the
     * server dispatch a second execution instead of re-attaching to the
     * first -- a silent duplicate run rather than a visible error.
     */
    public function stream(
        string $message,
        string $threadId,
        ?string $workspaceId = null,
        ?string $lastEventId = null,
        string $mode = 'auto',
        ?string $clientRequestId = null,
        ?string $messageId = null,
        ?string $idempotencyKey = null,
    ): ChatStream {
        self::requireText($message, 'message');
        if (mb_strlen(trim($message)) > self::MESSAGE_CONTENT_MAX) {
            // The server trims, then enforces this bound, then 422s. Naming
            // the limit here turns that into a sentence the caller can act
            // on. The constant is declared once rather than inlined, because
            // an undeclared bound is how a caller discovers a limit from a
            // failure.
            throw new ArgumentException(sprintf(
                'message must be at most %d characters after trimming, got %d.',
                self::MESSAGE_CONTENT_MAX,
                mb_strlen(trim($message)),
            ));
        }
        self::requireUuid($threadId, 'threadId');
        if (!in_array($mode, self::STREAM_MODES, true)) {
            throw new ArgumentException(sprintf(
                'mode must be one of "%s", got "%s".',
                implode('", "', self::STREAM_MODES),
                $mode,
            ));
        }
        if ($workspaceId !== null && $workspaceId !== '') {
            self::requireUuid($workspaceId, 'workspaceId');
        }
        if ($clientRequestId !== null && $clientRequestId !== '') {
            self::requireUuid($clientRequestId, 'clientRequestId');
        }
        if ($messageId !== null && $messageId !== '') {
            self::requireUuid($messageId, 'messageId');
        }

        $body = [
            'schema_version' => '1.0',
            'thread_id' => $threadId,
            'client_request_id' => ($clientRequestId !== null && $clientRequestId !== '')
                ? $clientRequestId
                : self::newClientRequestId(),
            'message' => [
                'id' => ($messageId !== null && $messageId !== '')
                    ? $messageId
                    : self::newUuid(),
                'content' => $message,
            ],
            'mode' => $mode,
        ];
        if ($workspaceId !== null && $workspaceId !== '') {
            // NOT a field of this operation's schema -- it belongs to thread
            // creation. Forwarded unchanged because it was already being
            // sent, and removing it would break a caller for no measured
            // gain. Deliberately not described as a contract field.
            $body['workspace_id'] = $workspaceId;
        }

        // POST /api/chat/stream is one of the five operations the contract
        // marks Idempotency-Key REQUIRED, and this argument was hardcoded to
        // null here, so no caller could supply one even knowing it was
        // needed: the parameter was not merely unexposed, the plumbing was
        // nailed shut. Caller value wins; otherwise one is minted.
        $headers = $this->client->headerLines(
            'application/x-ndjson',
            ($idempotencyKey !== null && $idempotencyKey !== '')
                ? $idempotencyKey
                : Client::newIdempotencyKey(),
            null,
        );
        $headers[] = 'Content-Type: application/json';
        if ($lastEventId !== null && $lastEventId !== '') {
            $headers[] = 'Last-Event-ID: ' . $lastEventId;
        }

        $options = $this->client->options();
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => json_encode($body, JSON_THROW_ON_ERROR),
                'timeout' => $options->streamTimeout,
                // The body is wanted even on a failure status, so the error
                // dialect can be parsed rather than reported as "unknown".
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $url = $this->client->urlFor(Paths::of('chat_stream'));
        $handle = @fopen($url, 'rb', false, $context);
        if ($handle === false) {
            throw new TransportException(sprintf(
                'POST %s failed before a response arrived.',
                Paths::of('chat_stream'),
            ));
        }

        [$status, $responseHeaders] = self::parseStatus($http_response_header ?? []);

        if ($status < 200 || $status >= 300) {
            $raw = stream_get_contents($handle);
            fclose($handle);
            $decoded = null;
            if (is_string($raw) && trim($raw) !== '') {
                try {
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $decoded = null;
                }
            }
            throw ApiException::fromResponse(
                $status,
                $decoded,
                $responseHeaders['x-request-id'] ?? null,
                $responseHeaders['retry-after'] ?? null,
            );
        }

        return new ChatStream($handle, $responseHeaders['x-request-id'] ?? '');
    }

    /**
     * @param list<string> $lines
     * @return array{0: int, 1: array<string, string>}
     */
    private static function parseStatus(array $lines): array
    {
        $status = 0;
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                // A redirect chain writes several status lines; the last one
                // is the response actually being read.
                $status = (int) $match[1];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        return [$status, $headers];
    }
}

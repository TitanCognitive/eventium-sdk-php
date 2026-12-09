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
use Eventium\Page;
use Eventium\Paths;
use Eventium\TransportException;

final class Chat extends Resource
{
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
     * No Idempotency-Key is sent, matching every other official SDK: the
     * idempotency here is the gateway's, and an operation that retries in
     * one language and not another is a portability trap.
     */
    public function createThread(
        ?string $mode = null,
        ?string $clientThreadId = null,
        ?string $title = null,
        ?string $workspaceId = null,
        ?string $projectId = null,
        ?string $channelId = null,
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
        // project_id is validated like workspace_id: the server 422s a non-UUID,
        // and naming the field here keeps a projectId refusal distinguishable
        // from a workspaceId one rather than arriving as an opaque gateway 422.
        if ($projectId !== null && $projectId !== '') {
            self::requireUuid($projectId, 'projectId');
        }

        $body = [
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
        return $this->client->request('POST', Paths::of('chat_threads'), [], $body);
    }

    /**
     * Opens a streamed turn with POST /api/chat/stream.
     *
     * The HTTP status is checked before this returns, so an authentication
     * or entitlement failure throws here rather than yielding an empty
     * stream. Close the returned stream when done.
     */
    public function stream(
        string $message,
        ?string $threadId = null,
        ?string $workspaceId = null,
        ?string $lastEventId = null,
    ): ChatStream {
        self::requireText($message, 'message');
        if ($workspaceId !== null && $workspaceId !== '') {
            self::requireUuid($workspaceId, 'workspaceId');
        }

        $body = ['message' => $message];
        if ($threadId !== null && $threadId !== '') {
            $body['thread_id'] = $threadId;
        }
        if ($workspaceId !== null && $workspaceId !== '') {
            $body['workspace_id'] = $workspaceId;
        }

        $headers = $this->client->headerLines('application/x-ndjson', null, null);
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

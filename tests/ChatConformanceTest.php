<?php

/**
 * The two chat operations, asserted ON THE WIRE.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Every assertion in this file reads the bytes the SDK actually put on a
 * socket, recorded by tests/server/router.php, rather than the arguments it
 * was given. That distinction is the whole reason the file exists: through
 * 0.1.0 this SDK built a POST /api/chat/threads with no Idempotency-Key and
 * a POST /api/chat/stream whose `message` was a string, both of which the
 * deployed gateway refuses with 422, and the suite was green because nothing
 * inspected the request. Measured against production on 2026-12-11:
 *
 *   POST /api/chat/threads   no Idempotency-Key -> 422 VALIDATION_FAILED,
 *                            details.field = "Idempotency-Key"
 *                            with the header    -> 201, thread created
 *   POST /api/chat/stream    {"message":"<str>"} -> 422 "message must be an
 *                            object."
 *   PUT  /api/workspaces/<uuid>/agent-selection  -> 405 method not allowed
 *   POST /api/workspaces/<uuid>/agent-selection  -> routed
 */

declare(strict_types=1);

namespace Eventium\Tests;

use Eventium\ApiException;
use Eventium\Client;
use Eventium\Options;
use PHPUnit\Framework\TestCase;

final class ChatConformanceTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var array<int, resource> */
    private static array $pipes = [];

    private static int $port = 0;

    private const THREAD = '11111111-1111-4111-8111-111111111111';
    private const WORKSPACE = '22222222-2222-4222-8222-222222222222';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public static function setUpBeforeClass(): void
    {
        self::$port = self::freePort();
        $log = __DIR__ . '/server/server.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ];
        // `exec ` so proc_terminate() signals php and not a shell whose
        // grandchild then outlives the suite. See ClientTest for the measured
        // version of that failure.
        $command = sprintf(
            'exec %s -S 127.0.0.1:%d %s',
            escapeshellarg(PHP_BINARY),
            self::$port,
            escapeshellarg(__DIR__ . '/server/router.php'),
        );
        self::$pipes = [];
        self::$server = proc_open($command, $descriptors, self::$pipes, __DIR__ . '/server');
        for ($i = 0; $i < 200; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $code, $message, 0.1);
            if ($probe !== false) {
                fclose($probe);
                return;
            }
            usleep(50_000);
        }
        self::fail('The test server did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            foreach (self::$pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            self::$pipes = [];
            proc_close(self::$server);
        }
        self::$server = null;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function clientFor(array $responses, bool $enforce = true): Client
    {
        file_put_contents(
            __DIR__ . '/server/script.json',
            json_encode([
                'responses' => $responses,
                'requests' => [],
                'enforceContract' => $enforce,
            ], JSON_THROW_ON_ERROR),
        );
        return new Client(new Options(
            baseUrl: 'http://127.0.0.1:' . self::$port,
            apiKey: 'evk_live_TOPSECRET',
            maxRetries: 0,
            initialBackoff: 0.001,
            maxBackoff: 0.005,
        ));
    }

    /** @return list<array<string, mixed>> */
    private function recorded(): array
    {
        $raw = (string) file_get_contents(__DIR__ . '/server/script.json');
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) && is_array($decoded['requests'] ?? null)
            ? $decoded['requests']
            : [];
    }

    /** @return array<string, mixed> */
    private function lastBody(): array
    {
        $recorded = $this->recorded();
        $last = end($recorded);
        self::assertIsArray($last, 'no request was recorded');
        $decoded = json_decode((string) ($last['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded, 'the request body was not a JSON object');
        return $decoded;
    }

    // -- the header ----------------------------------------------------

    public function testTheStreamRequestCarriesTheIdempotencyKeyHeader(): void
    {
        $client = $this->clientFor([
            ['status' => 200, 'body' => "{\"type\":\"done\",\"sequence\":1}\n",
             'contentType' => 'application/x-ndjson'],
        ]);
        $client->chat()->stream('hello', self::THREAD);

        $recorded = $this->recorded();
        $headers = $recorded[0]['headers'] ?? [];
        // The contract marks this path's header REQUIRED and this argument
        // was hardcoded null in the stream path, so no caller could supply
        // one even knowing it was needed.
        self::assertArrayHasKey('idempotency-key', $headers);
        self::assertMatchesRegularExpression(self::UUID, (string) $headers['idempotency-key']);
    }

    public function testACallerSuppliedKeyWinsOverTheMintedOne(): void
    {
        $client = $this->clientFor([['status' => 201, 'body' => '{"id":"t1"}']]);
        $client->chat()->createThread(null, null, null, null, null, null, 'caller-chosen-key');

        self::assertSame(
            'caller-chosen-key',
            (string) ($this->recorded()[0]['headers']['idempotency-key'] ?? ''),
        );
    }

    public function testEveryNonSafeRequestCarriesAKeyNotJustTheFiveNamedOnes(): void
    {
        // The contract declares the header required on five operations. The
        // gateway enforces it far more widely -- IdempotencyService::claim()
        // defaults to required=True across dozens of handlers -- so this
        // asserts the UNCONDITIONAL rule, which the contract cannot express.
        // /api/webhooks/test is NOT one of the five.
        $client = $this->clientFor([['status' => 200, 'body' => '{}']]);
        $client->webhooks()->sendTest('ping');

        $headers = $this->recorded()[0]['headers'] ?? [];
        self::assertArrayHasKey('idempotency-key', $headers);
        self::assertMatchesRegularExpression(self::UUID, (string) $headers['idempotency-key']);
    }

    public function testASafeRequestCarriesNoKey(): void
    {
        $client = $this->clientFor([['status' => 200, 'body' => '{"scopes":[]}']]);
        $client->me()->scopes();

        self::assertArrayNotHasKey(
            'idempotency-key',
            $this->recorded()[0]['headers'] ?? [],
            'a GET cannot create an effect and needs no key',
        );
    }

    public function testAMintedKeyDoesNotUnlockTheReplayOfAWrite(): void
    {
        // THE REGRESSION THIS GUARDS. Retry eligibility for a non-idempotent
        // method must stay keyed on a CALLER-supplied key or the server's own
        // retryable:true. If the key the SDK now mints for every POST
        // satisfied that rule instead, the SDK would start auto-retrying
        // writes on every path -- including those where there is no evidence
        // the server keeps a claim to deduplicate against, making the
        // "safe replay" a genuine duplicate write. The observable retry
        // behaviour must be UNCHANGED by the header becoming unconditional.
        $client = $this->clientFor([
            ['status' => 503, 'body' => '{}'],
            ['status' => 200, 'body' => '{}'],
        ]);
        $client = new Client(new Options(
            baseUrl: 'http://127.0.0.1:' . self::$port,
            apiKey: 'evk_live_TOPSECRET',
            maxRetries: 3,
            initialBackoff: 0.001,
            maxBackoff: 0.005,
        ));
        try {
            $client->webhooks()->sendTest('ping');
            self::fail('A 503 with no server statement must fail.');
        } catch (ApiException) {
            // Expected.
        }
        self::assertCount(
            1,
            $this->recorded(),
            'a MINTED key must not make a non-idempotent write replayable',
        );
    }

    // -- the stream body ----------------------------------------------

    public function testTheStreamBodyCarriesEveryRequiredField(): void
    {
        $client = $this->clientFor([
            ['status' => 200, 'body' => "{\"type\":\"done\",\"sequence\":1}\n",
             'contentType' => 'application/x-ndjson'],
        ]);
        $client->chat()->stream('hello', self::THREAD);

        $body = $this->lastBody();
        // The five the gateway names, walked one 422 at a time against
        // production. The old body was {"message": "<text>"}.
        foreach (['schema_version', 'thread_id', 'client_request_id', 'message', 'mode'] as $field) {
            self::assertArrayHasKey($field, $body, $field . ' is required by the gateway');
        }
        self::assertSame('1.0', $body['schema_version']);
        self::assertSame(self::THREAD, $body['thread_id']);
        self::assertMatchesRegularExpression(self::UUID, (string) $body['client_request_id']);
        self::assertSame('auto', $body['mode']);
    }

    public function testTheStreamMessageIsAnObjectWithAUuidId(): void
    {
        $client = $this->clientFor([
            ['status' => 200, 'body' => "{\"type\":\"done\",\"sequence\":1}\n",
             'contentType' => 'application/x-ndjson'],
        ]);
        $client->chat()->stream('hello', self::THREAD);

        $body = $this->lastBody();
        // "message must be an object." is the gateway's own sentence. And
        // message.id is required by the server but NOT surfaced at the top
        // level of the published schema, so a reader of the contract alone
        // would not know to send it.
        self::assertIsArray($body['message']);
        self::assertSame('hello', $body['message']['content'] ?? null);
        self::assertMatchesRegularExpression(self::UUID, (string) ($body['message']['id'] ?? ''));
    }

    public function testTheStreamModeEnumIsNotThreadCreationsEnum(): void
    {
        $client = $this->clientFor([['status' => 200, 'body' => '{}']]);
        // "single" and "multi" are thread creation's modes. This operation
        // accepts neither; conflating the two closed sets is the trap.
        try {
            $client->chat()->stream('hello', self::THREAD, null, null, 'single');
            self::fail('"single" is not a mode of this operation');
        } catch (\Eventium\ArgumentException) {
            // Expected.
        }
        // And refused BEFORE anything is sent, so the caller gets a sentence
        // naming the argument rather than the gateway's 422.
        self::assertSame([], $this->recorded(), 'no request must reach the wire');
    }

    public function testModeIsOptionalForTheCallerAndDefaultsToAuto(): void
    {
        // `mode` is OPTIONAL server-side and defaults to "auto" there, so the
        // client must not DEMAND it. It defaults it and sends it; a caller
        // omitting it is fine.
        $client = $this->clientFor([
            ['status' => 200, 'body' => "{\"type\":\"done\",\"sequence\":1}\n",
             'contentType' => 'application/x-ndjson'],
        ]);
        $client->chat()->stream('hello', self::THREAD);
        self::assertSame('auto', $this->lastBody()['mode'] ?? null);
    }

    public function testMessageContentIsBoundedBeforeTheRequestIsBuilt(): void
    {
        // The server trims then enforces 10000 and 422s. Naming the limit
        // client-side turns that into something the caller can act on.
        $client = $this->clientFor([['status' => 200, 'body' => '{}']]);
        try {
            $client->chat()->stream(
                str_repeat('x', \Eventium\Resources\Chat::MESSAGE_CONTENT_MAX + 1),
                self::THREAD,
            );
            self::fail('an over-long message must be refused');
        } catch (\Eventium\ArgumentException $exception) {
            self::assertStringContainsString('10000', $exception->getMessage());
        }
        self::assertSame([], $this->recorded());
    }

    public function testMessageContentAtTheBoundIsAccepted(): void
    {
        // AT the bound, not merely under it: an off-by-one here would refuse
        // a message the server accepts, which is the SDK inventing a limit.
        $client = $this->clientFor([
            ['status' => 200, 'body' => "{\"type\":\"done\",\"sequence\":1}\n",
             'contentType' => 'application/x-ndjson'],
        ]);
        $client->chat()->stream(
            str_repeat('x', \Eventium\Resources\Chat::MESSAGE_CONTENT_MAX),
            self::THREAD,
        );
        self::assertCount(1, $this->recorded());
    }

    // -- the response envelope -----------------------------------------

    public function testTheThreadIdIsReadFromTheEnvelopedResponse(): void
    {
        // PRODUCTION'S SHAPE. POST /api/chat/threads answers
        // {"schema_version":"1.0","thread":{...,"id":"<uuid>"}}. Reading `id`
        // off the TOP LEVEL returns null from a perfectly successful create,
        // which is what the java and kotlin SDKs shipped -- and nothing
        // failed, so nothing reported it.
        //
        // This was MASKED by the missing header: the call 422'd, so the
        // response path was never reached. A parsing bug cannot be found on a
        // request that never succeeds.
        $client = $this->clientFor([[
            'status' => 201,
            'body' => '{"schema_version":"1.0","thread":{"id":"' . self::THREAD
                . '","mode":"single"}}',
        ]]);
        $response = $client->chat()->createThread();

        self::assertSame(self::THREAD, \Eventium\Resources\Chat::threadIdFrom($response));
        self::assertSame('single', \Eventium\Resources\Chat::threadFrom($response)['mode'] ?? null);
    }

    public function testTheThreadIdIsAlsoReadFromAFlatResponse(): void
    {
        // BOTH shapes, not just the enveloped one: the contract declares no
        // schema for that 201, so it cannot adjudicate which is canonical,
        // and several fixtures return it flat. A client that understood only
        // the envelope would break on the form it handles today.
        $client = $this->clientFor([[
            'status' => 201,
            'body' => '{"id":"' . self::THREAD . '","mode":"multi"}',
        ]]);
        $response = $client->chat()->createThread('multi');

        self::assertSame(self::THREAD, \Eventium\Resources\Chat::threadIdFrom($response));
        self::assertSame('multi', \Eventium\Resources\Chat::threadFrom($response)['mode'] ?? null);
    }

    public function testThreadCreateSendsTheSchemaVersion(): void
    {
        $client = $this->clientFor([['status' => 201, 'body' => '{"id":"t1"}']]);
        $client->chat()->createThread();
        self::assertSame('1.0', $this->lastBody()['schema_version'] ?? null);
    }

    public function testAStreamWithoutAThreadIsRefusedByTheClient(): void
    {
        $client = $this->clientFor([['status' => 200, 'body' => '{}']]);
        // thread_id was OPTIONAL through 0.1.0, which made the one-argument
        // call printed in this SDK's own README build a request that cannot
        // succeed. Refusing here names the missing argument instead of
        // returning the gateway's 422.
        $this->expectException(\Eventium\ArgumentException::class);
        $client->chat()->stream('hello', '');
    }

    public function testResumingReusesTheSameClientRequestId(): void
    {
        $client = $this->clientFor([
            ['status' => 200, 'body' => "{\"type\":\"done\",\"sequence\":1}\n",
             'contentType' => 'application/x-ndjson'],
        ]);
        $chosen = '33333333-3333-4333-8333-333333333333';
        $client->chat()->stream('hello', self::THREAD, null, 'e1', 'auto', $chosen);

        // A reconnect carrying an UNKNOWN client_request_id makes the server
        // dispatch a second execution instead of re-attaching -- a silent
        // duplicate run. So a caller must be able to pin it, and the value
        // it pins has to reach the wire.
        self::assertSame($chosen, $this->lastBody()['client_request_id'] ?? null);
    }

    // -- the method ----------------------------------------------------

    public function testWorkspaceSelectionUsesPostAndNotPut(): void
    {
        $client = $this->clientFor([
            ['status' => 200, 'body' => '{}'],
            ['status' => 200, 'body' => '{}'],
        ]);
        $client->workspaces()->selectAgent(self::WORKSPACE, ['agent_id' => 'a1']);
        $client->workspaces()->selectMemory(self::WORKSPACE, ['memory_id' => 'm1']);

        $recorded = $this->recorded();
        // PUT answers 405 on both. The 405 arrives in the edge PROXY's
        // envelope, {"code":405,...}, not eventium.error.v1, so it never
        // reached the SDK's error handling and nothing named it.
        self::assertSame('POST', $recorded[0]['method'] ?? '');
        self::assertSame('POST', $recorded[1]['method'] ?? '');
        self::assertStringContainsString('agent-selection', (string) ($recorded[0]['target'] ?? ''));
        self::assertStringContainsString('memory-selection', (string) ($recorded[1]['target'] ?? ''));
    }

    // -- the guard itself ----------------------------------------------

    public function testTheTestGatewayRefusesAMissingRequiredHeaderLikeProduction(): void
    {
        // The guard is itself under test, because a guard nobody tried to
        // defeat is a guard nobody has tested.
        //
        // This deliberately does NOT go through the SDK, and the first
        // attempt to write it that way is worth recording: passing an empty
        // idempotency key to Client::request() does not produce a request
        // without the header, because Client::request mints one for every
        // non-safe method -- which is the fix working. A test that tried to
        // reach the router through the client would therefore have asserted
        // the guard while never exercising it, and would have passed for the
        // wrong reason. So the request below is built by hand on a socket.
        $this->clientFor([['status' => 201, 'body' => '{"id":"t1"}']]);

        $payload = '{"mode":"single"}';
        $request = "POST /api/chat/threads HTTP/1.1\r\n"
            . 'Host: 127.0.0.1:' . self::$port . "\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($payload) . "\r\n"
            . "Connection: close\r\n"
            . "\r\n"
            . $payload;

        $socket = fsockopen('127.0.0.1', self::$port, $code, $message, 2.0);
        self::assertNotFalse($socket, 'could not reach the test gateway');
        fwrite($socket, $request);
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        // Production's refusal, copied rather than invented: status 422,
        // code VALIDATION_FAILED, the field named in details.field.
        self::assertStringContainsString('422', explode("\r\n", $raw)[0]);
        $body = substr($raw, (int) strpos($raw, "\r\n\r\n") + 4);
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('VALIDATION_FAILED', $decoded['error']['code'] ?? null);
        self::assertSame('Idempotency-Key is required.', $decoded['error']['message'] ?? null);
        self::assertSame('Idempotency-Key', $decoded['error']['details']['field'] ?? null);
    }

    public function testTheGuardCanBeDefeatedOnlyByOptingOutInTheScript(): void
    {
        // The opt-out exists so a test that is NOT about conformance can
        // script a bare request, but it has to say so by name in the script.
        // SILENCE ENFORCES -- the default is strict, because the permissive
        // default is exactly what certified this defect through four
        // releases.
        $this->clientFor([['status' => 201, 'body' => '{"id":"t1"}']], false);

        $payload = '{"mode":"single"}';
        $request = "POST /api/chat/threads HTTP/1.1\r\n"
            . 'Host: 127.0.0.1:' . self::$port . "\r\n"
            . 'Content-Length: ' . strlen($payload) . "\r\n"
            . "Connection: close\r\n\r\n" . $payload;

        $socket = fsockopen('127.0.0.1', self::$port, $code, $message, 2.0);
        self::assertNotFalse($socket);
        fwrite($socket, $request);
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        self::assertStringContainsString('201', explode("\r\n", $raw)[0]);
    }

    public function testTheRequiredHeaderSetIsDerivedFromTheContractNotHandListed(): void
    {
        // Resolving $ref is load-bearing: EVERY parameter in this contract is
        // declared through a $ref, so reading an operation's `parameters`
        // list inline finds objects with no name, no `in` and no `required`
        // -- ZERO required headers, and a clean result. That blindness is the
        // mechanism by which the defect shipped. This asserts the resolved
        // view sees the five, so a future contract-only read fails here.
        $document = \Eventium\Contract::document();
        $found = [];
        foreach (($document['paths'] ?? []) as $path => $item) {
            foreach (($item['post'] ?? [])['parameters'] ?? [] as $parameter) {
                $resolved = $parameter;
                $guard = 0;
                while (isset($resolved['$ref']) && $guard++ < 10) {
                    $cursor = $document;
                    foreach (explode('/', substr((string) $resolved['$ref'], 2)) as $part) {
                        $cursor = $cursor[str_replace(['~1', '~0'], ['/', '~'], $part)] ?? null;
                        if ($cursor === null) {
                            break;
                        }
                    }
                    $resolved = is_array($cursor) ? $cursor : $resolved;
                    if (!is_array($cursor)) {
                        break;
                    }
                }
                if (
                    ($resolved['in'] ?? null) === 'header'
                    && ($resolved['required'] ?? false)
                    && ($resolved['name'] ?? '') === 'Idempotency-Key'
                ) {
                    $found[] = $path;
                }
            }
        }
        sort($found);

        // ASSERT THE MECHANISM, NOT A FROZEN LIST -- and the first version of
        // this test got that wrong in the most instructive way.
        //
        // It asserted $found === [the five operations]. That passed against
        // the 2026-12-09.3 pin and FAILED against 2026-08-11, which declares
        // the header required on SEVEN operations: the two
        // /api/marketplace/listings paths as well. So the test itself was a
        // hand-listed set that went stale across a re-pin -- exactly the
        // failure this guard's own comments warn about, committed inside the
        // guard. A test that pins the contract's contents cannot survive the
        // contract changing, which is the one thing a contract does.
        //
        // What is actually being claimed is narrower and version-independent:
        // resolving $ref finds required headers, and NOT resolving finds
        // none. That difference IS the defect's mechanism.
        self::assertNotEmpty(
            $found,
            'resolving $ref must find the required Idempotency-Key operations',
        );

        // The control, and it is the whole point: the same scan WITHOUT
        // resolution finds ZERO. An inline reader reports a clean result on a
        // contract that requires the header on every one of the operations
        // above -- which is how four releases shipped without it.
        $inline = 0;
        foreach (($document['paths'] ?? []) as $item) {
            foreach ((($item['post'] ?? [])['parameters'] ?? []) as $parameter) {
                if (
                    ($parameter['in'] ?? null) === 'header'
                    && ($parameter['required'] ?? false)
                ) {
                    $inline++;
                }
            }
        }
        self::assertSame(
            0,
            $inline,
            'every parameter in this contract is a $ref; if an inline read '
            . 'starts finding required headers the control for this test is '
            . 'no longer measuring anything',
        );

        // And the operations THIS SDK calls are covered, whatever else is.
        // A superset check, because the contract may require the header on
        // operations the SDK does not implement, and that is not this SDK's
        // problem to assert.
        foreach ([
            '/api/chat/stream',
            '/api/chat/threads',
            '/api/media/uploads/init',
            '/api/workspaces/{workspace_id}/agent-selection',
            '/api/workspaces/{workspace_id}/memory-selection',
        ] as $path) {
            self::assertContains(
                $path,
                $found,
                $path . ' must require Idempotency-Key in the pinned contract',
            );
        }
    }

    public function testTheContractDeclaresPostOnBothWorkspaceSelections(): void
    {
        // The source of the PUT/POST correction, asserted against the pinned
        // document rather than remembered.
        $document = \Eventium\Contract::document();
        foreach (['agent', 'memory'] as $which) {
            $item = $document['paths']['/api/workspaces/{workspace_id}/' . $which . '-selection'] ?? [];
            self::assertArrayHasKey('post', $item, $which . '-selection must publish POST');
            self::assertArrayNotHasKey('put', $item, $which . '-selection must NOT publish PUT');
        }
    }
}

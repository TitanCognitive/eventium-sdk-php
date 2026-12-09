<?php

/**
 * Configuration, redaction, retry and transport behaviour.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * The transport tests run PHP's built-in server on a real loopback port and
 * reach it through the same curl path used in production, because a stubbed
 * transport would test the stub.
 */

declare(strict_types=1);

namespace Eventium\Tests;

use Eventium\ApiException;
use Eventium\Client;
use Eventium\ConfigurationException;
use Eventium\Contract;
use Eventium\Options;
use Eventium\Page;
use Eventium\Paths;
use Eventium\Redaction;
use Eventium\RedirectException;
use Eventium\Retry;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var array<int, resource> */
    private static array $pipes = [];

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        self::$port = self::freePort();
        $router = __DIR__ . '/server/router.php';
        // stderr to a FILE, not a pipe. PHP's built-in server logs every
        // request to stderr; an unread pipe fills after a few hundred bytes
        // and the server blocks forever on the write. The suite hung with
        // no output at all until this was a file.
        $log = __DIR__ . '/server/server.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ];
        $command = sprintf(
            '%s -S 127.0.0.1:%d %s',
            escapeshellarg(PHP_BINARY),
            self::$port,
            escapeshellarg($router),
        );
        self::$pipes = [];
        self::$server = proc_open($command, $descriptors, self::$pipes, __DIR__ . '/server');

        // Wait for the port to accept, rather than sleeping a guessed
        // interval: a fixed sleep is either slower than it needs to be or
        // flaky, and usually both on different machines.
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
            // Every pipe must be closed BEFORE proc_close, which blocks
            // until the child exits. Leaving the stdin pipe open is a
            // documented way to deadlock there, and a test suite that hangs
            // on teardown looks exactly like one that hangs on a test.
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

    private static function baseUrl(): string
    {
        return 'http://127.0.0.1:' . self::$port;
    }

    /**
     * Resets the server's script and returns a client pointed at it.
     *
     * @param list<array{status: int, body: string, headers?: array<string, string>}> $responses
     */
    private function clientFor(array $responses, int $retries = 0): Client
    {
        file_put_contents(
            __DIR__ . '/server/script.json',
            json_encode(['responses' => $responses, 'requests' => []], JSON_THROW_ON_ERROR),
        );
        return new Client(new Options(
            baseUrl: self::baseUrl(),
            apiKey: 'evk_live_TOPSECRET',
            maxRetries: $retries,
            initialBackoff: 0.001,
            maxBackoff: 0.005,
        ));
    }

    /** @return list<array<string, mixed>> */
    private function recorded(): array
    {
        $raw = file_get_contents(__DIR__ . '/server/script.json');
        self::assertNotFalse($raw);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) && is_array($decoded['requests'] ?? null)
            ? $decoded['requests']
            : [];
    }

    /* -------------------------------------------------------- transport */

    public function testTheCredentialTravelsInAHeaderAndNotTheUrl(): void
    {
        $client = $this->clientFor([['status' => 200, 'body' => '{"status":"ok"}']]);

        $health = $client->health()->check();
        self::assertTrue(Page::healthIsOk($health));

        $last = $this->recorded()[0] ?? [];
        self::assertSame('evk_live_TOPSECRET', $last['headers']['x-api-key'] ?? null);
        self::assertSame('/api/health', $last['target'] ?? null);
        self::assertSame('GET', $last['method'] ?? null);
        self::assertStringNotContainsString('TOPSECRET', (string) ($last['target'] ?? ''));
        self::assertStringStartsWith('eventium-php/', (string) ($last['headers']['user-agent'] ?? ''));
    }

    public function testTheApiKeysCollectionIsReadFromTheWire(): void
    {
        // End to end over a socket, not against a hand-written fixture:
        // this is the exact response shape SDK-DEFECT-01 returned nothing
        // for.
        $client = $this->clientFor([[
            'status' => 200,
            'body' => '{"keys":[{"id":"k1","name":"one"},{"id":"k2"}]}',
        ]]);

        $keys = $client->apiKeys()->list();
        self::assertCount(2, $keys);
        self::assertSame('k1', Page::field($keys[0], 'id'));
    }

    public function testTheFlatCredentialDialectBecomesATypedError(): void
    {
        $client = $this->clientFor([[
            'status' => 401,
            'body' => '{"error":"Invalid API key"}',
        ]]);

        try {
            $client->apiKeys()->list();
            self::fail('An unauthenticated listing must fail.');
        } catch (ApiException $exception) {
            self::assertSame(401, $exception->status);
            self::assertStringContainsString('Invalid API key', $exception->getMessage());
            self::assertFalse($exception->retryable, 'A 401 must never be retryable.');
        }
    }

    public function testAnUnstated503IsRetryableButNotStated(): void
    {
        $client = $this->clientFor([['status' => 503, 'body' => '{}']]);

        try {
            $client->me()->scopes();
            self::fail('A 503 must fail.');
        } catch (ApiException $exception) {
            self::assertTrue($exception->retryable);
            self::assertFalse(
                $exception->retryableStated,
                'A 503 from a fail-closed gate is permanent; only the server knows which.',
            );
        }
    }

    public function testAGetIsRetriedAndAPostWithoutAKeyIsNot(): void
    {
        $client = $this->clientFor([
            ['status' => 503, 'body' => '{}'],
            ['status' => 503, 'body' => '{}'],
            ['status' => 200, 'body' => '{"items":[]}'],
        ], 3);
        $client->me()->scopes();
        self::assertCount(3, $this->recorded(), 'A GET should have been retried twice.');

        $client = $this->clientFor([
            ['status' => 503, 'body' => '{}'],
            ['status' => 503, 'body' => '{}'],
        ], 3);
        try {
            $client->webhooks()->sendTest('ping');
            self::fail('A 503 must fail.');
        } catch (ApiException) {
            // Expected.
        }
        self::assertCount(
            1,
            $this->recorded(),
            'A non-idempotent write must not be replayed on an inferred retryable.',
        );
    }

    public function testAStatedRetryableUnlocksAWrite(): void
    {
        $client = $this->clientFor([
            ['status' => 503, 'body' => '{"error":{"code":"X","retryable":true}}'],
            ['status' => 200, 'body' => '{}'],
        ], 3);

        $client->webhooks()->sendTest('ping');
        self::assertCount(2, $this->recorded(), 'A server statement permits a replay.');
    }

    public function testAThreadCreateMintsAClientThreadIdNotAHeader(): void
    {
        $client = $this->clientFor([['status' => 200, 'body' => '{"id":"t1"}']]);
        $client->chat()->createThread();

        $last = $this->recorded()[0] ?? [];
        // No Idempotency-Key: the idempotency is the gateway's, through
        // client_thread_id -> source_id, and every other SDK sends none.
        self::assertArrayNotHasKey('idempotency-key', $last['headers'] ?? []);
        self::assertStringContainsString('client_thread_id', (string) ($last['body'] ?? ''));
    }

    public function testANonUuidProjectIdIsRefusedAndTheErrorNamesTheField(): void
    {
        $client = $this->clientFor([['status' => 200, 'body' => '{"id":"t1"}']]);

        // A non-UUID projectId is refused before the request, and the message
        // names the field -- so a projectId refusal is tellable apart from a
        // workspaceId one. Two refusals differing only by field are what hide a
        // producer/consumer naming mismatch.
        try {
            $client->chat()->createThread(projectId: 'not-a-uuid');
            self::fail('a non-UUID projectId must be refused before the request');
        } catch (\Eventium\ArgumentException $e) {
            self::assertStringContainsString('projectId', $e->getMessage());
            self::assertStringNotContainsString('workspaceId', $e->getMessage());
        }

        // The mirror, so the field-naming is proven in both directions.
        try {
            $client->chat()->createThread(workspaceId: 'not-a-uuid');
            self::fail('a non-UUID workspaceId must be refused before the request');
        } catch (\Eventium\ArgumentException $e) {
            self::assertStringContainsString('workspaceId', $e->getMessage());
        }

        // Positive: a valid UUID passes validation and reaches the gateway.
        // Without it, a validator that rejected everything would also pass.
        $client->chat()->createThread(projectId: '123e4567-e89b-12d3-a456-426614174000');
        self::assertNotEmpty($this->recorded());
    }

    public function testACrossOriginRedirectIsRefused(): void
    {
        $client = $this->clientFor([[
            'status' => 302,
            'body' => '',
            'headers' => ['Location' => 'https://evil.example.com/collect'],
        ]]);

        try {
            $client->me()->scopes();
            self::fail('A redirect must be refused.');
        } catch (RedirectException $exception) {
            self::assertStringContainsString('evil.example.com', $exception->location);
        }
        self::assertCount(1, $this->recorded(), 'The redirect must not have been followed.');
    }

    public function testTheLoggerSeesTheRequestButNeverACredential(): void
    {
        $lines = [];
        file_put_contents(
            __DIR__ . '/server/script.json',
            json_encode([
                'responses' => [['status' => 200, 'body' => '{"status":"ok"}']],
                'requests' => [],
            ], JSON_THROW_ON_ERROR),
        );
        $client = new Client(new Options(
            baseUrl: self::baseUrl(),
            apiKey: 'evk_live_TOPSECRET123',
            maxRetries: 0,
            defaultHeaders: ['X-Tenant' => 'not-a-secret-but-still-private'],
            logger: static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        ));
        $client->health()->check();

        $logged = implode("\n", $lines);
        self::assertNotSame('', $logged, 'Nothing was logged; this test would be vacuous.');
        self::assertStringNotContainsString('TOPSECRET123', $logged);
        // No header VALUE appears either, secret or not -- a stronger
        // property than redacting known-secret names.
        self::assertStringNotContainsString('not-a-secret-but-still-private', $logged);
        self::assertStringContainsString('method=GET', $logged);
        self::assertStringContainsString('/api/health', $logged);
        self::assertStringContainsString('credential=X-Api-Key:', $logged);
        self::assertStringContainsString('redacted', $logged);
    }

    /* ---------------------------------------------------- configuration */

    public function testACredentialOverPlaintextIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('/plaintext/');
        new Client(new Options(baseUrl: 'http://api.eventium.ai', apiKey: 'evk_x'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function loopbackHosts(): iterable
    {
        yield 'localhost' => ['http://localhost:8000'];
        yield 'ipv4' => ['http://127.0.0.1:9'];
        yield 'ipv4 other' => ['http://127.3.2.1:9'];
    }

    /** @dataProvider loopbackHosts */
    public function testLoopbackIsExempt(string $baseUrl): void
    {
        $client = new Client(new Options(baseUrl: $baseUrl, apiKey: 'evk_x'));
        self::assertTrue($client->isAuthenticated());
    }

    /** @return iterable<string, array{0: string}> */
    public static function nonLoopbackHosts(): iterable
    {
        yield 'prefix trick' => ['http://127.evil.com'];
        yield 'suffix trick' => ['http://localhost.evil.com'];
        yield 'ip suffix trick' => ['http://127.0.0.1.evil.com'];
        yield 'private range' => ['http://10.0.0.1'];
    }

    /** @dataProvider nonLoopbackHosts */
    public function testOnlyLoopbackIsExempt(string $baseUrl): void
    {
        $this->expectException(ConfigurationException::class);
        new Client(new Options(baseUrl: $baseUrl, apiKey: 'evk_x'));
    }

    public function testTwoCredentialsAreRefused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('/not both/');
        new Client(new Options(apiKey: 'a', bearerToken: 'b'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function managedHeaders(): iterable
    {
        yield 'Authorization' => ['Authorization'];
        yield 'authorization' => ['authorization'];
        yield 'X-Api-Key' => ['X-Api-Key'];
        yield 'x-api-key' => ['x-api-key'];
    }

    /** @dataProvider managedHeaders */
    public function testACredentialHeaderCannotBeSmuggledIn(string $name): void
    {
        $this->expectException(ConfigurationException::class);
        new Client(new Options(defaultHeaders: [$name => 'value']));
    }

    /** @return iterable<string, array{0: string}> */
    public static function ordinaryHeaders(): iterable
    {
        // Refusing Cookie would be over-reach: a session cookie against a
        // development gateway is legitimate, and it is redacted either way.
        yield 'X-Tenant' => ['X-Tenant'];
        yield 'Cookie' => ['Cookie'];
        yield 'X-CSRF-Token' => ['X-CSRF-Token'];
    }

    /** @dataProvider ordinaryHeaders */
    public function testEveryOtherHeaderIsTheCallersBusiness(string $name): void
    {
        $client = new Client(new Options(defaultHeaders: [$name => 'value']));
        self::assertFalse($client->isAuthenticated());
    }

    public function testACredentialInTheUrlIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);
        new Client(new Options(baseUrl: 'https://user:pass@api.eventium.ai'));
    }

    public function testDebugOutputNeverPrintsACredential(): void
    {
        // PHP exposes every property to var_dump and print_r, so without
        // __debugInfo a client dumped while debugging something else prints
        // the key in full.
        $client = Client::withApiKey('evk_live_TOPSECRET123');
        $dumped = print_r($client->__debugInfo(), true);
        self::assertStringNotContainsString('TOPSECRET123', $dumped);
        self::assertStringContainsString('redacted', $dumped);

        ob_start();
        var_dump($client);
        $varDumped = (string) ob_get_clean();
        self::assertStringNotContainsString('TOPSECRET123', $varDumped);
    }

    /* --------------------------------------------------------- helpers */

    public function testMaskKeepsAPrefixAndTheLength(): void
    {
        self::assertSame('evk_...[redacted, len=15]', Redaction::mask('evk_live_abcdef'));
        self::assertSame('[redacted, len=2]', Redaction::mask('ab'));
        self::assertSame('[empty]', Redaction::mask(''));
        // A multibyte value must not be sliced mid-character.
        self::assertStringContainsString('redacted', Redaction::mask(str_repeat("\u{1F511}", 5)));
    }

    public function testNestedAndArrayedSecretsAreRedacted(): void
    {
        $redacted = Redaction::redactBody([
            'keys' => [['id' => 'k1', 'key' => 'evk_secret']],
            'nested' => ['token' => 't', 'safe' => 'visible'],
        ]);
        $encoded = json_encode($redacted, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('evk_secret', $encoded);
        self::assertStringContainsString('visible', $encoded);
    }

    public function testASlashInAnIdCannotAddAPathSegment(): void
    {
        $filled = Paths::fill('/api/api-keys/{key_id}', 'key_id', '../admin');
        self::assertSame('/api/api-keys/..%2Fadmin', $filled);
        self::assertStringNotContainsString('/admin', $filled);
    }

    public function testBackoffIsBoundedAndActuallyJittered(): void
    {
        $options = new Options(initialBackoff: 0.5, maxBackoff: 8.0, maxRetryAfter: 30.0);
        $draws = [];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            for ($i = 0; $i < 40; $i++) {
                $draws[] = Retry::backoff($options, $attempt, null);
            }
        }
        // Assert the sample exists BEFORE asserting a property of every
        // member of it: a bounds check over an empty array verifies nothing
        // and reads as green.
        self::assertCount(240, $draws);
        foreach ($draws as $draw) {
            self::assertGreaterThanOrEqual(0.0, $draw);
            self::assertLessThanOrEqual(8.0, $draw);
        }
        self::assertGreaterThan(10, count(array_unique($draws)), 'Full jitter must spread.');
    }

    public function testRetryAfterIsHonouredButCapped(): void
    {
        $options = new Options(maxRetryAfter: 30.0);
        self::assertSame(30.0, Retry::backoff($options, 0, 3600.0));
        self::assertSame(2.0, Retry::backoff($options, 0, 2.0));
    }

    public function testTheTwelveNamespacesAreReachable(): void
    {
        $client = Client::withApiKey('evk_x');
        $built = [
            $client->health(), $client->platform(), $client->me(), $client->apiKeys(),
            $client->webhooks(), $client->chat(), $client->mcp(), $client->skills(),
            $client->marketplace(), $client->documents(), $client->media(),
            $client->workspaces(),
        ];
        self::assertCount(12, $built);
        self::assertSame('2026-08-11', $client->contractVersion());
        self::assertSame('2026-08-11', Contract::version());
    }
}

<?php

/**
 * The examples are RUN, not displayed.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * A README snippet that no longer compiles is the cheapest documentation
 * defect to ship and the most expensive to discover, because the person who
 * finds it concludes the SDK is broken. So each example is executed as a
 * real subprocess against the scripted gateway, and its exit status and
 * output are asserted.
 *
 * Each example also gets a credential, and the output is searched for it.
 * An example that prints a key teaches every reader to print a key.
 */

declare(strict_types=1);

namespace Eventium\Tests;

use Eventium\Contract;
use PHPUnit\Framework\TestCase;

final class ExamplesTest extends TestCase
{
    /** A credential shape that is obviously fake and obviously searchable. */
    private const KEY = 'evk_live_EXAMPLESECRET0123456789';

    /** @var resource|null */
    private static $server;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        self::$port = self::freePort();
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']];
        // `exec ` is load-bearing. proc_open() with a STRING command runs it
        // through `sh -c`, so proc_terminate() below signals the SHELL and the
        // `php -S` grandchild survives, orphaned, with the suite already green.
        // Measured: the suite printed OK (76 tests, 1307 assertions) and the CI
        // step still hung until the runner's 30m timeout killed it, because two
        // leaked servers outlived it. `exec` replaces the shell with php, so the
        // pid proc_terminate() signals IS the server.
        $command = sprintf(
            'exec %s -S 127.0.0.1:%d %s',
            escapeshellarg(PHP_BINARY),
            self::$port,
            escapeshellarg(__DIR__ . '/server/router.php'),
        );
        $pipes = [];
        self::$server = proc_open($command, $descriptors, $pipes, __DIR__ . '/server');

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
     * Runs an example against the scripted gateway.
     *
     * @param list<array{status: int, body: string, contentType?: string}> $responses
     * @return array{0: int, 1: string, 2: string}
     */
    private function runExample(string $name, array $responses, string ...$arguments): array
    {
        file_put_contents(
            __DIR__ . '/server/script.json',
            json_encode(['responses' => $responses, 'requests' => []], JSON_THROW_ON_ERROR),
        );

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../examples/' . $name);
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, null, [
            // Loopback is the one place a credential over plaintext is
            // allowed, and that exemption is itself under test elsewhere.
            'EVENTIUM_BASE_URL' => 'http://127.0.0.1:' . self::$port,
            'EVENTIUM_API_KEY' => self::KEY,
            'PATH' => getenv('PATH') ?: '',
        ]);
        self::assertIsResource($process, 'the example did not start');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        return [$status, $stdout, $stderr];
    }

    private function assertNoCredentialAnywhere(string $stdout, string $stderr): void
    {
        foreach ([$stdout, $stderr] as $stream) {
            self::assertStringNotContainsString(self::KEY, $stream, 'an example printed the credential');
            self::assertStringNotContainsString('EXAMPLESECRET', $stream, 'an example printed part of the credential');
        }
    }

    public function testHealthExampleRunsWithoutACredentialBeingPrinted(): void
    {
        [$status, $out, $err] = $this->runExample('health.php', [
            ['status' => 200, 'body' => '{"status": "ok"}'],
        ]);

        self::assertSame(0, $status, 'health.php failed: ' . $err);
        // The PROPERTIES, not one rendering of them: the example reports
        // health, names the contract it implements, and says which gateway
        // it asked. Pinning the exact column layout makes this test fail on
        // a cosmetic change and pass on a behavioural one.
        self::assertStringContainsString('health: ok', $out);
        self::assertStringContainsString('contract ' . Contract::version(), $out);
        self::assertStringContainsString('gateway:', $out);
        $this->assertNoCredentialAnywhere($out, $err);
    }

    public function testApiKeysExampleReadsTheCollectionFromAnObject(): void
    {
        // The response is an OBJECT with the collection under a key. An
        // example that reads it as a bare array prints "0 key(s)" from a
        // good response -- SDK-DEFECT-01, demonstrated rather than described.
        [$status, $out, $err] = $this->runExample('api_keys.php', [
            ['status' => 200, 'body' => '{"keys": [{"id": "k_1", "name": "ci"}, {"id": "k_2", "name": "local"}]}'],
        ]);

        self::assertSame(0, $status, 'api_keys.php failed: ' . $err);
        // Two, not zero. That count IS the defect this test exists for;
        // the words around it are not.
        self::assertStringContainsString('2 keys', $out);
        self::assertStringNotContainsString('0 keys', $out);
        self::assertStringContainsString('k_1', $out);
        self::assertStringContainsString('k_2', $out);
        $this->assertNoCredentialAnywhere($out, $err);
    }

    public function testApiKeysExampleReportsAnErrorDialectRatherThanCrashing(): void
    {
        // The flat credential-layer dialect, which is what every 401 looks
        // like and which is NOT the documented envelope.
        [$status, $out, $err] = $this->runExample('api_keys.php', [
            ['status' => 401, 'body' => '{"error": "Invalid API key"}'],
        ]);

        self::assertSame(1, $status, 'a 401 must be a non-zero exit');
        self::assertStringContainsString('401', $err);
        // The server's OWN message has to survive the dialect
        // normalisation. A client that reports every 401 as "unknown error"
        // is the failure this dialect handling exists to prevent.
        self::assertStringContainsString('Invalid API key', $err);
        $this->assertNoCredentialAnywhere($out, $err);
    }

    public function testChatStreamExampleCompletesATurn(): void
    {
        $ndjson = implode("\n", [
            '{"type":"response.delta","data":{"delta":"hel"},"sequence":1,"event_id":"e1"}',
            '{"type":"response.delta","data":{"delta":"lo"},"sequence":2,"event_id":"e2"}',
            '{"type":"done","sequence":3,"event_id":"e3"}',
        ]) . "\n";

        [$status, $out, $err] = $this->runExample('chat_stream.php', [
            // TWO responses now: the example creates a thread before it
            // streams, because a turn with no thread_id is a 422.
            ['status' => 201, 'body' => '{"id":"11111111-1111-4111-8111-111111111111"}'],
            ['status' => 200, 'body' => $ndjson, 'contentType' => 'application/x-ndjson'],
        ], 'say hello');

        self::assertSame(0, $status, 'chat_stream.php failed: ' . $err);
        self::assertStringContainsString('hello', $out);
        // A COMPLETED turn warns about nothing. Asserting the absence of
        // the incompleteness warning is the property; a "[completed]"
        // marker is one way to render it.
        self::assertStringNotContainsString('incomplete', $err);
        $this->assertNoCredentialAnywhere($out, $err);
    }

    public function testChatStreamExampleFailsOnATurnThatStopsEarly(): void
    {
        // A 200 whose stream never reaches `done`. The transport succeeded;
        // the turn did not. An example that exits 0 here would teach the
        // exact mistake the SDK exists to prevent.
        $ndjson = implode("\n", [
            '{"type":"response.delta","data":{"delta":"half an ans"},"sequence":1,"event_id":"e1"}',
        ]) . "\n";

        [$status, $out, $err] = $this->runExample('chat_stream.php', [
            ['status' => 201, 'body' => '{"id":"11111111-1111-4111-8111-111111111111"}'],
            ['status' => 200, 'body' => $ndjson, 'contentType' => 'application/x-ndjson'],
        ], 'say hello');

        self::assertSame(1, $status, 'an unterminated stream must not exit 0');
        self::assertStringContainsString('ended without its terminal event', $err);
        // The resume point itself, whatever label it is printed under: a
        // caller cannot resume without the id, and can resume without the
        // header name.
        self::assertStringContainsString('e1', $err, 'the resume point must be reported');
        $this->assertNoCredentialAnywhere($out, $err);
    }

    public function testEveryExampleIsSyntacticallyValid(): void
    {
        $examples = glob(__DIR__ . '/../examples/*.php') ?: [];
        self::assertGreaterThanOrEqual(4, count($examples), 'the examples directory is empty');

        foreach ($examples as $example) {
            $output = [];
            $status = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($example) . ' 2>&1', $output, $status);
            self::assertSame(0, $status, basename($example) . ': ' . implode("\n", $output));
        }
    }

    public function testTheReadmeLinksOnlyExamplesThatExist(): void
    {
        // The README names the examples in a table. A table entry for a file
        // that does not exist is the documented-but-missing defect in
        // miniature.
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        preg_match_all('/examples\/(\w+\.php)/', $readme, $matches);

        self::assertNotEmpty($matches[1], 'the README names no examples at all');
        foreach (array_unique($matches[1]) as $named) {
            self::assertFileExists(__DIR__ . '/../examples/' . $named);
        }
    }
}

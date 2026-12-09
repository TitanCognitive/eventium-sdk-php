<?php

/**
 * NDJSON streaming behaviour.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * ChatStream takes an open stream resource, so the whole NDJSON state
 * machine is exercised against php://memory -- real bytes, real line
 * splitting, no server required. The HTTP layer around it is covered
 * separately in ClientTest.
 */

declare(strict_types=1);

namespace Eventium\Tests;

use Eventium\ChatEvent;
use Eventium\ChatStream;
use Eventium\StreamException;
use PHPUnit\Framework\TestCase;

final class StreamTest extends TestCase
{
    /** @param list<string> $lines */
    private static function streamOf(array $lines): ChatStream
    {
        $handle = fopen('php://memory', 'r+b');
        self::assertNotFalse($handle);
        fwrite($handle, implode("\n", $lines) . "\n");
        rewind($handle);
        return new ChatStream($handle, 'req_test');
    }

    public function testACompleteTurnStreamsAndReportsCompleted(): void
    {
        // The real envelope: the payload is under "data", not at the top
        // level.
        $stream = self::streamOf([
            '{"type":"response.delta","data":{"delta":"Hel"},"sequence":1,"event_id":"e1"}',
            '{"type":"response.delta","data":{"delta":"lo"},"sequence":2,"event_id":"e2"}',
            '{"type":"done","sequence":3,"event_id":"e3"}',
        ]);

        self::assertSame('Hello', $stream->collectText());
        self::assertTrue($stream->completed());
        self::assertSame('e3', $stream->lastEventId());
        self::assertSame('req_test', $stream->requestId());
    }

    public function testATopLevelTextIsNotThePayload(): void
    {
        // The assertion that fails if the payload is read from the top
        // level. The Rust SDK shipped that bug with fixtures written to
        // match it -- SDK-DEFECT-01's failure mode, inside the programme
        // built to prevent it.
        $flat = new ChatEvent(['type' => 'response.delta', 'text' => 'hi']);
        self::assertSame('', $flat->text(), 'A top-level `text` is not the event payload.');

        foreach (['delta', 'text', 'content'] as $key) {
            $nested = new ChatEvent(['type' => 'response.delta', 'data' => [$key => 'hi']]);
            self::assertSame('hi', $nested->text(), "data.$key was not read.");
        }

        // Precedence, same as every other official SDK.
        $both = new ChatEvent([
            'type' => 'response.delta',
            'data' => ['content' => 'c', 'text' => 't', 'delta' => 'd'],
        ]);
        self::assertSame('d', $both->text());

        // Only a delta carries text.
        $done = new ChatEvent(['type' => 'done', 'data' => ['delta' => 'hi']]);
        self::assertSame('', $done->text());
    }

    public function testATurnThatStopsEarlyIsAnErrorNotAnEnd(): void
    {
        // No done event. A 200 is not a completed turn, and reporting this
        // as a clean end is how a truncated reply gets stored as a complete
        // one.
        $stream = self::streamOf([
            '{"type":"response.delta","data":{"delta":"par"},"sequence":1,"event_id":"e1"}',
        ]);

        try {
            $stream->collectText();
            self::fail('A truncated turn must be an error.');
        } catch (StreamException $exception) {
            self::assertStringContainsString('terminal', $exception->getMessage());
        }
        self::assertFalse($stream->completed());
        self::assertSame('e1', $stream->lastEventId(), 'The resume point must survive.');
    }

    public function testAnErrorEventInsideA200IsAnError(): void
    {
        $stream = self::streamOf([
            '{"type":"response.delta","data":{"delta":"x"},"sequence":1}',
            '{"type":"error","data":{"message":"the model refused"},"sequence":2}',
        ]);

        $seen = 0;
        try {
            foreach ($stream->events() as $event) {
                $seen++;
            }
            self::fail('An in-stream error event must surface as a failure.');
        } catch (StreamException $exception) {
            self::assertStringContainsString(
                'refused',
                $exception->getMessage(),
                'The server own message must survive.',
            );
        }
        self::assertSame(1, $seen);
    }

    public function testEventsOutOfOrderAreRefused(): void
    {
        $stream = self::streamOf([
            '{"type":"response.delta","data":{"delta":"a"},"sequence":2}',
            '{"type":"response.delta","data":{"delta":"b"},"sequence":1}',
        ]);

        $this->expectException(StreamException::class);
        $this->expectExceptionMessageMatches('/backwards/');
        foreach ($stream->events() as $event) {
            // Draining is the point; the second event must throw.
        }
    }

    public function testABlankLineIsAHeartbeatNotAnEnd(): void
    {
        $stream = self::streamOf([
            '{"type":"response.delta","data":{"delta":"a"},"sequence":1}',
            '',
            '{"type":"done","sequence":2}',
        ]);

        self::assertSame('a', $stream->collectText());
        self::assertTrue($stream->completed());
    }

    public function testAnUnparseableLineIsSkippedNotFatal(): void
    {
        $stream = self::streamOf([
            '{"type":"response.delta","data":{"delta":"a"},"sequence":1}',
            'not json at all',
            '{"type":"done","sequence":2}',
        ]);

        self::assertSame('a', $stream->collectText());
        self::assertTrue($stream->completed());
    }

    public function testTerminalEventsAreExactlyThree(): void
    {
        foreach (['done', 'error', 'request.cancelled'] as $type) {
            self::assertTrue((new ChatEvent(['type' => $type]))->isTerminal(), $type);
        }
        self::assertFalse((new ChatEvent(['type' => 'response.delta']))->isTerminal());
    }
}

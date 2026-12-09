<?php

/**
 * NDJSON streaming for /api/chat/stream.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Three things about this endpoint drive the design:
 *
 *   - It is NDJSON, not SSE. One JSON object per line.
 *   - The HTTP status is sent BEFORE the first token exists, so a failure
 *     arrives inside a 200 as an error event. A client that checks only the
 *     status reports a failed turn as a success with no content.
 *   - A stream that stops early looks exactly like one that finished. The
 *     difference is the terminal done event, which is why completed()
 *     exists and why ending without one throws rather than returning.
 */

declare(strict_types=1);

namespace Eventium;

final class ChatStream
{
    /** @var resource|null */
    private $handle;

    private bool $completed = false;
    private ?int $lastSequence = null;
    private string $lastEventId = '';

    /** @param resource $handle An open stream of the response body. */
    public function __construct($handle, private readonly string $requestId = '')
    {
        $this->handle = $handle;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }

    /**
     * Whether a terminal event was seen.
     *
     * False after an early exit, which is the honest reading of a partial
     * answer: it was not finished, it was stopped.
     */
    public function completed(): bool
    {
        return $this->completed;
    }

    /**
     * The newest event id seen. Pass it back as lastEventId to RESUME a
     * turn rather than re-run it.
     */
    public function lastEventId(): string
    {
        return $this->lastEventId;
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    /**
     * Reads the turn event by event.
     *
     * @return \Generator<int, ChatEvent>
     * @throws StreamException For an in-stream error event, for events out
     *     of sequence order, and for a stream that ended without its
     *     terminal event.
     */
    public function events(): \Generator
    {
        if (!is_resource($this->handle)) {
            throw new StreamException('The stream is closed.');
        }

        while (($line = fgets($this->handle)) !== false) {
            $event = $this->handle($line);
            if ($event !== null) {
                yield $event;
            }
            // A blank or unparseable line is skipped rather than ending the
            // turn: a heartbeat must not look like an end.
        }

        if (!$this->completed) {
            // The connection closed between the last delta and the terminal
            // event. Reporting this as a clean end is how a truncated reply
            // gets stored as a complete one.
            throw new StreamException(sprintf(
                'The stream ended without its terminal event; the turn did not '
                . 'finish. Resume from last_event_id="%s".',
                $this->lastEventId,
            ));
        }
    }

    /**
     * Accumulates the whole turn's text.
     *
     * @throws StreamException If the turn did not finish.
     */
    public function collectText(): string
    {
        $out = '';
        foreach ($this->events() as $event) {
            $out .= $event->text();
        }
        return $out;
    }

    private function handle(string $line): ?ChatEvent
    {
        $trimmed = trim($line);
        if ($trimmed === '') {
            return null;
        }
        try {
            $raw = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($raw)) {
            return null;
        }

        $event = new ChatEvent($raw);

        $sequence = $event->sequence();
        if ($sequence !== null) {
            if ($this->lastSequence !== null && $sequence <= $this->lastSequence) {
                // Out of order or replayed. Silently accepting it would
                // duplicate or reorder text in the rendered answer.
                throw new StreamException(sprintf(
                    'Event sequence went backwards: %d then %d.',
                    $this->lastSequence,
                    $sequence,
                ));
            }
            $this->lastSequence = $sequence;
        }
        $id = $event->id();
        if ($id !== null && $id !== '') {
            $this->lastEventId = $id;
        }

        if ($event->type() === 'error') {
            $this->completed = true;
            $message = $event->data()['message'] ?? null;
            throw new StreamException(
                is_string($message) && $message !== ''
                    ? $message
                    : 'The gateway reported an error inside the stream.',
            );
        }
        if ($event->isTerminal()) {
            $this->completed = true;
        }
        return $event;
    }
}

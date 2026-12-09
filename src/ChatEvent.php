<?php

/**
 * One event of a chat turn.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * The payload lives under "data", not at the top level: the envelope is
 * {type, event_id, sequence, data: {...}}. That is observed behaviour --
 * the contract types /api/chat/stream as application/x-ndjson with no
 * schema -- and it is kept identical to the Python and C SDKs.
 */

declare(strict_types=1);

namespace Eventium;

final class ChatEvent
{
    /** @param array<string, mixed> $raw */
    public function __construct(public readonly array $raw)
    {
    }

    /** The event's type, or "". */
    public function type(): string
    {
        $type = $this->raw['type'] ?? null;
        return is_string($type) ? $type : '';
    }

    /**
     * The event's payload object, or an empty array.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $data = $this->raw['data'] ?? null;
        return is_array($data) ? $data : [];
    }

    /**
     * The incremental text of a response.delta event, or "".
     *
     * The delta, text, content precedence is the same as every other
     * official SDK's.
     */
    public function text(): string
    {
        if ($this->type() !== 'response.delta') {
            return '';
        }
        $data = $this->data();
        foreach (['delta', 'text', 'content'] as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value)) {
                return $value;
            }
        }
        return '';
    }

    /** The event id, used to resume. */
    public function id(): ?string
    {
        $id = $this->raw['event_id'] ?? null;
        return is_string($id) ? $id : null;
    }

    /** The event's monotonic sequence, if it has one. */
    public function sequence(): ?int
    {
        $sequence = $this->raw['sequence'] ?? null;
        return is_int($sequence) ? $sequence : null;
    }

    /** Whether this event ends the stream. */
    public function isTerminal(): bool
    {
        return in_array($this->type(), ['done', 'error', 'request.cancelled'], true);
    }
}

<?php

/**
 * Base for the twelve namespaces.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Operations the platform implements but does not publish are ABSENT from
 * these classes. That is a boundary, not an omission: an undocumented route
 * carries no compatibility guarantee, and a client that called one would
 * break its users on a deployment they could not see.
 *
 * There is no Projects namespace, because the published contract has no
 * projects collection. Me::scopes() is the discovery operation.
 */

declare(strict_types=1);

namespace Eventium\Resources;

use Eventium\ArgumentException;
use Eventium\Client;

abstract class Resource
{
    public function __construct(protected readonly Client $client)
    {
    }

    protected static function requireText(string $value, string $name): void
    {
        if (trim($value) === '') {
            throw new ArgumentException(sprintf('%s must not be empty.', $name));
        }
    }

    protected static function requireUuid(string $value, string $name): void
    {
        self::requireText($value, $name);
        $pattern = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}'
            . '-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
        if (preg_match($pattern, $value) !== 1) {
            throw new ArgumentException(sprintf('%s must be a UUID, got "%s".', $name, $value));
        }
    }

    /**
     * The `mode` enum of POST /api/chat/stream.
     *
     * A DIFFERENT closed set from thread creation's single/multi. Conflating
     * the two sends "single" to an operation that accepts none of it.
     *
     * @var list<string>
     */
    public const STREAM_MODES = ['auto', 'write', 'rule'];

    /**
     * Mints a client_request_id for one streamed turn.
     *
     * This is the turn's DURABLE EXECUTION IDENTITY, not a trace id. The
     * gateway uses it to decide whether an arriving request is a new turn or
     * a reconnect to one already running, so a reconnect carrying an unknown
     * value makes the server dispatch a SECOND execution rather than
     * re-attaching to the first -- a silent duplicate run rather than a
     * visible error. Mint it once per logical turn and re-send the same value
     * when resuming.
     */
    protected static function newClientRequestId(): string
    {
        return self::newUuid();
    }

    /**
     * Mints a UUIDv4 from the OS entropy source.
     *
     * Not a uuid package: one function is not worth a dependency in a
     * library other people's projects must install.
     */
    protected static function newClientThreadId(): string
    {
        return self::newUuid();
    }

    /** Mints a UUIDv4 from the OS entropy source. */
    public static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant 1
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}

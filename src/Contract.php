<?php

/**
 * The pinned API contract, shipped with the package.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * A copy of the document the gateway serves at /api/openapi.json ships in
 * the package, so a client can state which contract it implements without a
 * network call. The pin_contract check asserts this copy is byte-identical
 * to the authoritative snapshot.
 */

declare(strict_types=1);

namespace Eventium;

final class Contract
{
    private static ?string $raw = null;

    /** @var array<string, mixed>|null */
    private static ?array $parsed = null;

    /** The pinned OpenAPI document, as JSON text. */
    public static function json(): string
    {
        if (self::$raw === null) {
            $path = __DIR__ . '/../contract/openapi.json';
            $contents = @file_get_contents($path);
            if ($contents === false) {
                // The file ships with the package, so a missing one is a
                // packaging error rather than anything a caller did.
                // Failing loudly is correct: a client that silently reports
                // "contract unknown" is worse than one that cannot start.
                throw new EventiumException(sprintf(
                    'The pinned contract is missing from the package (%s). This SDK '
                    . 'cannot state which contract it implements.',
                    $path,
                ));
            }
            self::$raw = $contents;
        }
        return self::$raw;
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        if (self::$parsed === null) {
            $decoded = json_decode(self::json(), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new EventiumException('The pinned contract is not a JSON object.');
            }
            self::$parsed = $decoded;
        }
        return self::$parsed;
    }

    /** The contract's info.version, e.g. "2026-12-10.1". */
    public static function version(): string
    {
        $info = self::document()['info'] ?? null;
        $version = is_array($info) ? ($info['version'] ?? null) : null;
        return is_string($version) ? $version : '';
    }

    /**
     * Every path the contract publishes.
     *
     * @return list<string>
     */
    public static function paths(): array
    {
        $paths = self::document()['paths'] ?? null;
        return is_array($paths) ? array_keys($paths) : [];
    }

    /** Whether the contract publishes $path. */
    public static function publishes(string $path): bool
    {
        return in_array($path, self::paths(), true);
    }
}

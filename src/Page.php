<?php

/**
 * Resolving the collection out of a page response.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * The gateway does not use one property name for every collection. Which
 * name a given operation uses is part of the contract, and a client that
 * hardcodes one is correct for one endpoint and silently empty for the rest.
 */

declare(strict_types=1);

namespace Eventium;

final class Page
{
    /**
     * Keys the gateway has used for a page's collection, in precedence
     * order.
     *
     * New keys are APPENDED, never inserted: precedence is observable
     * behaviour for a response carrying two of them, so inserting one would
     * silently change which collection an existing caller receives.
     *
     * "keys" was missing from this list in all four official SDKs until
     * 2026-11-12 (SDK-DEFECT-01), which made the API-keys listing return an
     * empty collection from a perfectly good response -- indistinguishable
     * from an account with no keys. The guard against a repeat is not
     * vigilance but ContractTest::testEveryContractCollectionKeyIsRecognised,
     * which derives the required set from the pinned contract instead of
     * trusting this list to be complete.
     *
     * @var list<string>
     */
    public const COLLECTION_KEYS = [
        'items', 'data', 'results', 'threads', 'scopes', 'tools',
        'skills', 'endpoints', 'deliveries', 'events', 'listings', 'keys',
        // api_key_scopes/models added 2026-12-02 with the 37/42 re-pin; appended, never inserted.
        'api_key_scopes', 'models',
        // access_overlays/privileged_grants added 2026-12-10 with the 2026-12-09.3 re-pin,
        // by the same contract-DERIVED guard. CapabilityDocumentV1 grew both, so
        // GET /api/me/capabilities returned [] from a 200 -- a caller cannot tell
        // "no overlays" from "the SDK did not look". Four languages, four independent
        // derivations, one defect.
        'access_overlays', 'privileged_grants',
    ];

    /**
     * The collection inside a page response, or an empty array.
     *
     * A bare list is a collection. An associative array is searched for the
     * first recognised key whose value is A LIST -- the value check matters
     * because "keys" is an ordinary English word and some other response may
     * use it for a scalar or an object, which is not a page.
     *
     * @return list<mixed>
     */
    public static function items(mixed $page): array
    {
        if (!is_array($page)) {
            return [];
        }
        if (array_is_list($page)) {
            return $page;
        }
        foreach (self::COLLECTION_KEYS as $key) {
            $value = $page[$key] ?? null;
            if (is_array($value) && array_is_list($value)) {
                return $value;
            }
        }
        return [];
    }

    /** The opaque cursor for the next page, if there is one. */
    public static function nextCursor(mixed $page): ?string
    {
        if (!is_array($page)) {
            return null;
        }
        foreach (['next_cursor', 'nextCursor', 'cursor', 'next'] as $key) {
            $value = $page[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        return null;
    }

    /** A string field from a decoded object, or the fallback. */
    public static function field(mixed $value, string $name, string $fallback = ''): string
    {
        if (!is_array($value)) {
            return $fallback;
        }
        $field = $value[$name] ?? null;
        return is_string($field) ? $field : $fallback;
    }

    /**
     * Whether the gateway reported healthy.
     *
     * /api/health has answered both {"status":"ok"} and {"ok":true} across
     * releases, so both are accepted and anything else reads as not healthy
     * rather than being guessed at.
     */
    public static function healthIsOk(mixed $health): bool
    {
        if (!is_array($health)) {
            return false;
        }
        if (($health['ok'] ?? null) === true) {
            return true;
        }
        return in_array($health['status'] ?? null, ['ok', 'healthy'], true);
    }
}

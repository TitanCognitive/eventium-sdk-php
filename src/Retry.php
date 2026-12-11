<?php

/**
 * When a request may be sent again, and how long to wait.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * The rule that matters is the second one. A non-idempotent request that
 * failed TRANSIENTLY may already have been applied -- the gateway could have
 * processed it and lost the response -- so replaying it risks a silent
 * duplicate. A duplicate is worse than a visible error, so this SDK does not
 * retry one unless the CALLER supplied an idempotency key or the server
 * itself said retryable: true.
 *
 * "CALLER" is emphatic as of 2026-12-11, when the SDK began sending an
 * Idempotency-Key on every non-safe request because the gateway requires one.
 * A key this SDK MINTED must not satisfy the rule below, or every POST on
 * every path silently becomes auto-retryable -- including paths where there
 * is no evidence the server keeps a claim to deduplicate against, which makes
 * the replay a genuine duplicate write rather than a safe one. Client::request
 * therefore tracks the caller's key separately from the one it puts on the
 * wire and passes only the caller's here, so this SDK's observable retry
 * behaviour did not change when the header became unconditional.
 */

declare(strict_types=1);

namespace Eventium;

final class Retry
{
    public static function isIdempotent(string $method): bool
    {
        return in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'], true);
    }

    public static function shouldRetry(
        \Throwable $failure,
        string $method,
        ?string $idempotencyKey,
        int $attempt,
        int $maxRetries,
    ): bool {
        if ($attempt >= $maxRetries) {
            return false;
        }

        $retryable = match (true) {
            $failure instanceof ApiException => $failure->retryable,
            $failure instanceof TransportException => true,
            default => false,
        };
        if (!$retryable) {
            return false;
        }

        // $idempotencyKey is the CALLER's, never a minted one. Client::request
        // enforces that distinction; see the file header.
        if (self::isIdempotent($method) || ($idempotencyKey !== null && $idempotencyKey !== '')) {
            return true;
        }

        // Non-idempotent, no key: only an explicit server statement unlocks
        // a replay. An inferred retryable is this SDK's guess, and a guess
        // is not a good enough reason to risk applying a write twice.
        return $failure instanceof ApiException
            && $failure->retryableStated
            && $failure->retryable;
    }

    /**
     * How long to wait before the next attempt, in seconds.
     *
     * Full jitter: uniform over [0, capped exponential] rather than
     * capped/2 + jitter. Full jitter spreads a thundering herd properly; the
     * half-and-jitter variant leaves every client waking in the same half of
     * the window.
     */
    public static function backoff(Options $options, int $attempt, ?float $stated): float
    {
        if ($stated !== null) {
            // Honoured, but capped: a mistaken or hostile Retry-After must
            // not be able to park a caller for an hour.
            if ($stated < 0.0) {
                return 0.0;
            }
            return min($stated, $options->maxRetryAfter);
        }

        $ceiling = $options->initialBackoff;
        for ($i = 0; $i < $attempt && $ceiling < $options->maxBackoff; $i++) {
            $ceiling *= 2;
        }
        $ceiling = min($ceiling, $options->maxBackoff);
        if ($ceiling <= 0.0) {
            return 0.0;
        }
        // random_int for a uniform draw without relying on mt_rand's seeding.
        return random_int(0, (int) round($ceiling * 1000)) / 1000.0;
    }
}

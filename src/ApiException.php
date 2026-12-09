<?php

/**
 * A non-2xx response, normalised across three wire dialects.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * The gateway speaks three and documents one:
 *
 *   1. eventium.error.v1 -- {"error": {"code", "message", "retryable", ...}},
 *      the documented envelope.
 *   2. A flat {"error": "Invalid API key"}, produced by the credential layer
 *      before any handler runs. Every 401 looks like this.
 *   3. The framework's own {"code": 405, "message": ...} for an unrouted path.
 *
 * A client that understands only the documented envelope reports every
 * authentication failure as "unknown error".
 */

declare(strict_types=1);

namespace Eventium;

final class ApiException extends EventiumException
{
    /**
     * @param array<string, mixed> $details The remaining error fields, redacted.
     */
    public function __construct(
        public readonly int $status,
        /** The server's code, or a synthetic HTTP_<status>. */
        public readonly string $errorCode,
        string $message,
        /**
         * Whether a retry may succeed. Read it together with
         * $retryableStated: the gateway answers 503 both for a transient
         * failure and for a permanently closed entitlement gate, so this is
         * only trustworthy when the server actually said it.
         */
        public readonly bool $retryable,
        /** True when the SERVER stated it; false when this SDK inferred it. */
        public readonly bool $retryableStated,
        public readonly ?string $requestId,
        /** The capability a 403 named, if it named one. */
        public readonly ?string $capability,
        public readonly ?float $retryAfterSeconds,
        public readonly array $details,
    ) {
        $rendered = sprintf('[%d %s] %s', $status, $errorCode, $message);
        if ($requestId !== null && $requestId !== '') {
            $rendered .= sprintf(' (request_id=%s)', $requestId);
        }
        parent::__construct($rendered, $status);
    }

    /**
     * Statuses this SDK retries when the server made no statement.
     *
     * 503 is here, and that is exactly why $retryableStated exists: a 503
     * from a fail-closed entitlement gate is permanent, and only the server
     * can say which kind it is.
     */
    public static function statusIsRetryable(int $status): bool
    {
        return in_array($status, [408, 425, 429, 500, 502, 503, 504], true);
    }

    public static function fromResponse(
        int $status,
        mixed $body,
        ?string $requestId,
        ?string $retryAfterHeader,
    ): self {
        $code = '';
        $message = '';
        $retryable = false;
        $retryableStated = false;
        $capability = null;
        $retryAfter = null;
        $details = [];

        $error = is_array($body) ? ($body['error'] ?? null) : null;

        if (is_array($error)) {
            // Dialect 1: the documented envelope.
            $code = is_string($error['code'] ?? null) ? $error['code'] : '';
            $message = is_string($error['message'] ?? null) ? $error['message'] : '';
            if (is_bool($error['retryable'] ?? null)) {
                $retryable = $error['retryable'];
                $retryableStated = true;
            }
            $capability = is_string($error['capability'] ?? null) ? $error['capability'] : null;
            if (($requestId === null || $requestId === '')
                && is_string($error['request_id'] ?? null)
            ) {
                $requestId = $error['request_id'];
            }
            if (is_numeric($error['retry_after'] ?? null)) {
                $retryAfter = (float) $error['retry_after'];
            }
            $details = Redaction::redactBody($error);
        } elseif (is_string($error)) {
            // Dialect 2: the flat credential-layer string.
            $message = $error;
        } elseif (is_array($body)) {
            // Dialect 3: the framework's own shape. Its "code" is an integer
            // status, not a string code, so it is not used as one -- that
            // would produce codes like "405" that collide with nothing and
            // mean nothing.
            $message = is_string($body['message'] ?? null) ? $body['message'] : '';
        }

        if ($retryAfter === null && $retryAfterHeader !== null && is_numeric($retryAfterHeader)) {
            // Only delta-seconds. The HTTP-date form is ignored on purpose:
            // acting on an absolute timestamp means trusting the client
            // clock, and a skewed clock turns a polite wait into a hot loop.
            $retryAfter = (float) $retryAfterHeader;
        }
        if ($message === '') {
            $message = sprintf('HTTP %d', $status);
        }
        if ($code === '') {
            $code = sprintf('HTTP_%d', $status);
        }
        if (!$retryableStated) {
            $retryable = self::statusIsRetryable($status);
        }

        return new self(
            $status,
            $code,
            $message,
            $retryable,
            $retryableStated,
            $requestId,
            $capability,
            $retryAfter,
            $details,
        );
    }
}

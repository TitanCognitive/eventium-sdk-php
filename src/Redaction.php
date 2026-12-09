<?php

/**
 * Secret redaction for logs and exception text.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * A secret is redacted by WHERE it appears, not by trying to recognise it:
 * an allow-list of body fields is a fixed, auditable set, whereas a pattern
 * that spots "things that look like keys" fails open the first time the
 * format changes.
 *
 * There is no header list here. This client logs no header value at all,
 * which is stronger than redacting a set of known names -- a header this SDK
 * has never heard of still cannot leak. The narrower question of which
 * headers a caller may not SET is MANAGED_CREDENTIAL_HEADERS, and it is
 * deliberately only the two this SDK sends itself, matching every other
 * official SDK.
 */

declare(strict_types=1);

namespace Eventium;

final class Redaction
{
    public const REDACTED = '[REDACTED]';

    /**
     * JSON keys whose value is never printed, lower-case.
     *
     * The same list every official Eventium SDK uses: a value redacted in
     * one language must be redacted in all of them.
     *
     * @var list<string>
     */
    public const SECRET_BODY_KEYS = [
        'key', 'api_key', 'apikey', 'secret', 'client_secret',
        'signing_secret', 'password', 'new_password', 'token',
        'access_token', 'refresh_token', 'id_token', 'authorization',
        'session',
    ];

    /**
     * The two headers this SDK sets itself, and so the two a caller may not
     * set through the options.
     *
     * @var list<string>
     */
    public const MANAGED_CREDENTIAL_HEADERS = ['authorization', 'x-api-key'];

    public static function isManagedCredentialHeader(string $name): bool
    {
        return in_array(strtolower($name), self::MANAGED_CREDENTIAL_HEADERS, true);
    }

    /**
     * Renders a known credential as a short, non-reusable fingerprint.
     *
     * The length is kept because "the key I configured is 0 characters long"
     * is the single most common cause of a 401, and it cannot be read off a
     * fully blanked value.
     */
    public static function mask(?string $value): string
    {
        if ($value === null || $value === '') {
            return '[empty]';
        }
        // mb_* so a multibyte value is counted and sliced by characters.
        // Byte slicing would cut a sequence in half and corrupt the log line.
        $length = mb_strlen($value, 'UTF-8');
        $keep = 4;
        if ($length <= $keep) {
            return sprintf('[redacted, len=%d]', $length);
        }
        return sprintf(
            '%s...[redacted, len=%d]',
            mb_substr($value, 0, $keep, 'UTF-8'),
            $length,
        );
    }

    /**
     * Replaces the value of every secret key, at any depth.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    public static function redactBody(array $value): array
    {
        $out = [];
        foreach ($value as $key => $inner) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_BODY_KEYS, true)) {
                $out[$key] = self::REDACTED;
                continue;
            }
            // Arrays are walked too. A list of credential objects is exactly
            // the shape the API-keys listing returns, so stopping at the top
            // level would redact nothing on the one response that most needs
            // it.
            $out[$key] = is_array($inner) ? self::redactBody($inner) : $inner;
        }
        return $out;
    }
}

<?php

/**
 * Client configuration, and the credential rules it enforces.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Every rule here is a refusal rather than a warning. A credential sent
 * somewhere it should not go cannot be un-sent, so the only useful time to
 * object is before the request exists.
 */

declare(strict_types=1);

namespace Eventium;

final class Options
{
    public const DEFAULT_BASE_URL = 'https://api.eventium.ai';

    /** @param array<string, string> $defaultHeaders */
    public function __construct(
        public string $baseUrl = self::DEFAULT_BASE_URL,
        public ?string $apiKey = null,
        public ?string $bearerToken = null,
        public float $connectTimeout = 10.0,
        public float $requestTimeout = 30.0,
        public float $streamTimeout = 300.0,
        public int $maxRetries = 3,
        public float $initialBackoff = 0.5,
        public float $maxBackoff = 8.0,
        public float $maxRetryAfter = 30.0,
        public bool $followRedirects = false,
        public ?string $userAgent = null,
        public array $defaultHeaders = [],
        /** @var (callable(string): void)|null */
        public mixed $logger = null,
    ) {
    }

    /**
     * Reads EVENTIUM_API_KEY, EVENTIUM_BEARER_TOKEN and EVENTIUM_BASE_URL.
     * Values already set win.
     */
    public function fromEnvironment(): self
    {
        $key = getenv('EVENTIUM_API_KEY');
        if (is_string($key) && $key !== '' && ($this->apiKey === null || $this->apiKey === '')) {
            $this->apiKey = $key;
        }
        $token = getenv('EVENTIUM_BEARER_TOKEN');
        if (is_string($token) && $token !== ''
            && ($this->bearerToken === null || $this->bearerToken === '')
        ) {
            $this->bearerToken = $token;
        }
        $base = getenv('EVENTIUM_BASE_URL');
        if (is_string($base) && $base !== '') {
            $this->baseUrl = $base;
        }
        return $this;
    }

    /**
     * Validates and returns the normalised base URL.
     *
     * @throws ConfigurationException
     */
    public function validate(): string
    {
        $baseUrl = rtrim($this->baseUrl, '/');
        if (!str_starts_with($baseUrl, 'http://') && !str_starts_with($baseUrl, 'https://')) {
            throw new ConfigurationException(sprintf(
                'The base URL must be http:// or https://, got "%s".',
                $baseUrl,
            ));
        }
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['host'])) {
            throw new ConfigurationException(sprintf('The base URL is not a URL: "%s".', $baseUrl));
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            // userinfo in the authority is a credential in a URL, which ends
            // up in logs, proxies and Referer headers.
            throw new ConfigurationException(
                'The base URL must not carry credentials in the URL.',
            );
        }

        $hasKey = $this->apiKey !== null && $this->apiKey !== '';
        $hasToken = $this->bearerToken !== null && $this->bearerToken !== '';
        if ($hasKey && $hasToken) {
            throw new ConfigurationException(
                'Set an API key or a bearer token, not both: the gateway applies one, '
                . 'and silently ignoring the other is worse than refusing.',
            );
        }
        if ($hasKey && trim((string) $this->apiKey) === '') {
            throw new ConfigurationException('The API key is blank.');
        }
        if ($hasToken && trim((string) $this->bearerToken) === '') {
            throw new ConfigurationException('The bearer token is blank.');
        }

        if (($hasKey || $hasToken)
            && ($parts['scheme'] ?? '') === 'http'
            && !self::isLoopback($parts['host'])
        ) {
            throw new ConfigurationException(sprintf(
                'Refusing to send a credential over plaintext to %s. Use https://, '
                . 'or a loopback host for local testing.',
                $baseUrl,
            ));
        }

        foreach (array_keys($this->defaultHeaders) as $name) {
            if (Redaction::isManagedCredentialHeader((string) $name)) {
                throw new ConfigurationException(sprintf(
                    '"%s" cannot be set through defaultHeaders: a credential supplied '
                    . 'this way bypasses the plaintext and mutual-exclusion checks. '
                    . 'Use apiKey or bearerToken.',
                    $name,
                ));
            }
        }

        return $baseUrl;
    }

    /**
     * Whether the host is one a plaintext credential may reach.
     *
     * Exact matches only: "127.evil.com" and "localhost.evil.com" are not
     * loopback, and a prefix test would say they were.
     */
    public static function isLoopback(string $host): bool
    {
        $host = trim($host, '[]');
        if (in_array($host, ['localhost', '::1', '0.0.0.0'], true)) {
            return true;
        }
        if (!str_starts_with($host, '127.')) {
            return false;
        }
        $parts = explode('.', $host);
        if (count($parts) !== 4) {
            return false;
        }
        foreach ($parts as $part) {
            if ($part === '' || !ctype_digit($part)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{0: string, 1: string}|null The credential header, if any. */
    public function credentialHeader(): ?array
    {
        if ($this->apiKey !== null && $this->apiKey !== '') {
            return ['X-Api-Key', $this->apiKey];
        }
        if ($this->bearerToken !== null && $this->bearerToken !== '') {
            return ['Authorization', 'Bearer ' . $this->bearerToken];
        }
        return null;
    }
}

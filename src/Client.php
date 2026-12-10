<?php

/**
 * The HTTP client: one request, its retries, and the response.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Transport is ext-curl rather than a package. Guzzle is excellent and is
 * also a dependency tree this SDK would impose on every consumer, and curl
 * is present in every PHP installation that can reach an HTTPS API at all.
 */

declare(strict_types=1);

namespace Eventium;

use Eventium\Resources\ApiKeys;
use Eventium\Resources\Chat;
use Eventium\Resources\Documents;
use Eventium\Resources\Health;
use Eventium\Resources\Marketplace;
use Eventium\Resources\Mcp;
use Eventium\Resources\Me;
use Eventium\Resources\Media;
use Eventium\Resources\Platform;
use Eventium\Resources\Skills;
use Eventium\Resources\Webhooks;
use Eventium\Resources\Workspaces;

final class Client
{
    public const VERSION = '0.1.5';

    private readonly string $baseUrl;

    public function __construct(private readonly Options $options = new Options())
    {
        $this->baseUrl = $this->options->validate();
    }

    /** A client from an API key, with every other default. */
    public static function withApiKey(string $key): self
    {
        return new self(new Options(apiKey: $key));
    }

    /** A client configured entirely from the environment. */
    public static function fromEnvironment(): self
    {
        return new self((new Options())->fromEnvironment());
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Whether a credential is CONFIGURED -- not whether it is accepted.
     * Only a request establishes that; see Me::verifyCredential().
     */
    public function isAuthenticated(): bool
    {
        return $this->options->credentialHeader() !== null;
    }

    public function contractVersion(): string
    {
        return Contract::version();
    }

    public function options(): Options
    {
        return $this->options;
    }

    /**
     * Keeps the credential out of var_dump and print_r.
     *
     * PHP exposes every property of an object to those, so without this a
     * client dumped while debugging something else prints the API key in
     * full. __debugInfo is the hook that covers var_dump; the masked value
     * is what it shows.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $credential = $this->options->credentialHeader();
        return [
            'baseUrl' => $this->baseUrl,
            'credential' => $credential === null
                ? 'none'
                : $credential[0] . ':' . Redaction::mask($credential[1]),
            'contract' => Contract::version(),
        ];
    }

    private function log(string $message): void
    {
        $logger = $this->options->logger;
        if (is_callable($logger)) {
            $logger($message);
        }
    }

    /** @param array<string, string> $query */
    public function urlFor(string $path, array $query = []): string
    {
        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    /**
     * Every header this SDK sends, as curl wants them.
     *
     * @return list<string>
     */
    public function headerLines(string $accept, ?string $idempotencyKey, ?string $requestId): array
    {
        $lines = [
            'Accept: ' . $accept,
            'User-Agent: ' . ($this->options->userAgent ?? 'eventium-php/' . self::VERSION),
        ];
        foreach ($this->options->defaultHeaders as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $credential = $this->options->credentialHeader();
        if ($credential !== null) {
            $lines[] = $credential[0] . ': ' . $credential[1];
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $lines[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        if ($requestId !== null && $requestId !== '') {
            $lines[] = 'X-Request-ID: ' . $requestId;
        }
        return $lines;
    }

    /**
     * Sends a request and decodes the JSON response.
     *
     * @param array<string, string> $query
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        ?string $idempotencyKey = null,
        ?string $requestId = null,
    ): mixed {
        $url = $this->urlFor($path, $query);

        for ($attempt = 0; ; $attempt++) {
            $credential = $this->options->credentialHeader();
            $this->log(sprintf(
                'eventium request method=%s url=%s credential=%s attempt=%d',
                $method,
                $url,
                // The header NAME plus a mask. Never the value, and never
                // any other header's value.
                $credential === null
                    ? 'none'
                    : $credential[0] . ':' . Redaction::mask($credential[1]),
                $attempt,
            ));

            try {
                return $this->perform($method, $url, $body, $idempotencyKey, $requestId);
            } catch (ApiException | TransportException $failure) {
                $stated = $failure instanceof ApiException
                    ? $failure->retryAfterSeconds
                    : null;

                if (!Retry::shouldRetry(
                    $failure,
                    $method,
                    $idempotencyKey,
                    $attempt,
                    $this->options->maxRetries,
                )) {
                    throw $failure;
                }

                $wait = Retry::backoff($this->options, $attempt, $stated);
                $this->log(sprintf(
                    'eventium retry attempt=%d in=%.3fs reason=%s',
                    $attempt + 1,
                    $wait,
                    $failure->getMessage(),
                ));
                usleep((int) round($wait * 1_000_000));
            }
        }
    }

    private function perform(
        string $method,
        string $url,
        mixed $body,
        ?string $idempotencyKey,
        ?string $requestId,
    ): mixed {
        $headers = $this->headerLines('application/json', $idempotencyKey, $requestId);
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('Could not initialise curl.');
        }

        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            // Redirects are decided here, not by curl, so refusing one is a
            // typed exception naming the destination rather than a generic
            // transport failure.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => (int) ceil($this->options->connectTimeout),
            CURLOPT_TIMEOUT => (int) ceil($this->options->requestTimeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        $raw = curl_exec($handle);
        if ($raw === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new TransportException(sprintf(
                '%s %s failed before a response arrived: %s',
                $method,
                $url,
                $error,
            ));
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($status >= 300 && $status < 400) {
            $location = $responseHeaders['location'] ?? '';
            if (!$this->options->followRedirects) {
                $this->log('eventium refused a redirect to ' . $location);
                throw new RedirectException($location);
            }
            // Even when enabled, only same-origin: a redirect that changes
            // host would carry the credential somewhere the caller never
            // named.
            if (!str_starts_with($location, $this->baseUrl)) {
                $this->log('eventium refused a cross-origin redirect to ' . $location);
                throw new RedirectException($location);
            }
        }

        $decoded = null;
        if (is_string($raw) && trim($raw) !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                // A gateway error page is commonly not JSON. The status
                // still has to be reported.
                $decoded = null;
            }
        }

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw ApiException::fromResponse(
            $status,
            $decoded,
            $responseHeaders['x-request-id'] ?? null,
            $responseHeaders['retry-after'] ?? null,
        );
    }

    public function health(): Health
    {
        return new Health($this);
    }

    public function platform(): Platform
    {
        return new Platform($this);
    }

    public function me(): Me
    {
        return new Me($this);
    }

    public function apiKeys(): ApiKeys
    {
        return new ApiKeys($this);
    }

    public function webhooks(): Webhooks
    {
        return new Webhooks($this);
    }

    public function chat(): Chat
    {
        return new Chat($this);
    }

    public function mcp(): Mcp
    {
        return new Mcp($this);
    }

    public function skills(): Skills
    {
        return new Skills($this);
    }

    public function marketplace(): Marketplace
    {
        return new Marketplace($this);
    }

    public function documents(): Documents
    {
        return new Documents($this);
    }

    public function media(): Media
    {
        return new Media($this);
    }

    public function workspaces(): Workspaces
    {
        return new Workspaces($this);
    }
}

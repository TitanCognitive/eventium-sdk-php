<?php

/**
 * Webhook endpoints, event types and deliveries.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Eventium\Resources;

use Eventium\ArgumentException;
use Eventium\Client;
use Eventium\Page;
use Eventium\Paths;

final class Webhooks extends Resource
{
    /** @return list<mixed> */
    public function eventTypes(): array
    {
        return Page::items($this->client->request('GET', Paths::of('webhook_events')));
    }

    /** @return list<mixed> */
    public function listEndpoints(): array
    {
        return Page::items($this->client->request('GET', Paths::of('webhook_endpoints')));
    }

    /**
     * POST /api/webhooks/endpoints.
     *
     * @param list<string> $events
     */
    public function createEndpoint(
        string $url,
        array $events,
        ?string $description = null,
    ): mixed {
        self::requireText($url, 'url');
        if (!str_starts_with($url, 'https://')) {
            throw new ArgumentException(
                'A webhook destination must be https://: the gateway posts signed '
                . 'payloads to it.',
            );
        }
        $body = ['url' => $url, 'events' => $events];
        if ($description !== null && $description !== '') {
            $body['description'] = $description;
        }
        return $this->client->request('POST', Paths::of('webhook_endpoints'), [], $body);
    }

    /**
     * PATCH /api/webhooks/endpoints/{endpoint_id}. Omitted fields are left
     * unchanged.
     *
     * @param array<string, mixed> $patch
     */
    public function updateEndpoint(string $endpointId, array $patch): mixed
    {
        self::requireText($endpointId, 'endpointId');
        return $this->client->request(
            'PATCH',
            Paths::fill(Paths::of('webhook_endpoint_item'), 'endpoint_id', $endpointId),
            [],
            $patch,
        );
    }

    /**
     * DELETE /api/webhooks/endpoints/{endpoint_id}.
     *
     * $hard requests permanent removal; the default deactivates and is
     * reversible.
     */
    public function deleteEndpoint(string $endpointId, bool $hard = false): mixed
    {
        self::requireText($endpointId, 'endpointId');
        $query = $hard ? ['hard' => 'true'] : [];
        return $this->client->request(
            'DELETE',
            Paths::fill(Paths::of('webhook_endpoint_item'), 'endpoint_id', $endpointId),
            $query,
        );
    }

    /**
     * GET /api/webhooks/deliveries. A limit of 0 or less is omitted.
     *
     * @return list<mixed>
     */
    public function deliveries(int $limit = 0): array
    {
        $query = $limit > 0 ? ['limit' => (string) $limit] : [];
        return Page::items(
            $this->client->request('GET', Paths::of('webhook_deliveries'), $query),
        );
    }

    /**
     * POST /api/webhooks/test. Every argument is optional.
     *
     * @param array<string, mixed>|null $data
     */
    public function sendTest(
        ?string $eventType = null,
        ?string $endpointId = null,
        ?array $data = null,
    ): mixed {
        $body = [];
        if ($eventType !== null && $eventType !== '') {
            $body['event_type'] = $eventType;
        }
        if ($endpointId !== null && $endpointId !== '') {
            $body['endpoint_id'] = $endpointId;
        }
        if ($data !== null) {
            $body['data'] = $data;
        }
        return $this->client->request('POST', Paths::of('webhook_test'), [], $body);
    }
}

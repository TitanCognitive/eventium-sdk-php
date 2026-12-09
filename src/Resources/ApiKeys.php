<?php

/**
 * Developer API keys.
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

final class ApiKeys extends Resource
{
    /**
     * GET /api/api-keys.
     *
     * The collection is read through Page::items rather than by naming
     * "keys" here. Reaching past that abstraction is how SDK-DEFECT-01
     * happened.
     *
     * @return list<mixed>
     */
    public function list(): array
    {
        return Page::items($this->client->request('GET', Paths::of('api_keys')));
    }

    /**
     * POST /api/api-keys.
     *
     * The response carries the secret ONCE and never again. Store it before
     * discarding the value, and do not log the whole response.
     *
     * @param list<string> $scopes
     */
    public function create(string $name, array $scopes = []): mixed
    {
        self::requireText($name, 'name');
        $body = ['name' => $name];
        if ($scopes !== []) {
            $body['scopes'] = $scopes;
        }
        return $this->client->request('POST', Paths::of('api_keys'), [], $body);
    }

    /** DELETE /api/api-keys/{key_id} */
    public function delete(string $keyId): mixed
    {
        self::requireText($keyId, 'keyId');
        return $this->client->request(
            'DELETE',
            Paths::fill(Paths::of('api_key_item'), 'key_id', $keyId),
        );
    }
}

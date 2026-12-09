<?php

/**
 * Identity, scopes and capabilities.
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
use Eventium\ApiException;

final class Me extends Resource
{
    /**
     * GET /api/me/scopes -- the contexts this credential can address.
     *
     * This is the project-discovery operation. The published contract has
     * NO /projects collection.
     *
     * @return list<mixed>
     */
    public function scopes(): array
    {
        return Page::items($this->client->request('GET', Paths::of('me_scopes')));
    }

    /**
     * GET /api/me/capabilities.
     *
     * Answers 404 for a scope the credential does not own, and 503 when the
     * entitlement authority is unreachable -- it fails closed, so do NOT
     * read a 503 as "no access".
     */
    public function capabilities(?string $workspaceId = null): mixed
    {
        $query = [];
        if ($workspaceId !== null && $workspaceId !== '') {
            self::requireUuid($workspaceId, 'workspaceId');
            $query['workspace_id'] = $workspaceId;
        }
        return $this->client->request('GET', Paths::of('me_capabilities'), $query);
    }

    /**
     * Confirms the configured credential is accepted, cheaply.
     *
     * Returns false only for a genuine 401. Any other failure throws,
     * because "the gateway is down" and "your key is wrong" are different
     * answers, and collapsing them is how a service tells someone to rotate
     * a key that was fine.
     */
    public function verifyCredential(): bool
    {
        try {
            $this->client->request('GET', Paths::of('me_scopes'));
            return true;
        } catch (ApiException $exception) {
            if ($exception->status === 401) {
                return false;
            }
            throw $exception;
        }
    }

    /** Whether a capability document grants a capability. */
    public static function allows(mixed $document, string $capability): bool
    {
        if (!is_array($document)) {
            return false;
        }
        foreach (Page::items($document['capabilities'] ?? null) as $granted) {
            if ($granted === $capability) {
                return true;
            }
        }
        return false;
    }
}

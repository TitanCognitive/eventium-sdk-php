<?php

/**
 * Per-workspace agent and memory selection.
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

final class Workspaces extends Resource
{
    /**
     * POST /api/workspaces/{workspace_id}/agent-selection.
     *
     * CORRECTED 2026-12-11: this sent PUT, and said PUT, through every
     * release to 0.1.0. The contract declares POST, and the gateway routes
     * only POST. Measured:
     *
     *   PUT  /api/workspaces/<uuid>/agent-selection -> 405 method not allowed
     *   POST /api/workspaces/<uuid>/agent-selection -> routed
     *
     * The 405 was especially hard to see from an application, because it
     * comes back in the edge PROXY's envelope ({"code":405,...}) rather than
     * the gateway's eventium.error.v1 dialect, so it never reached the error
     * handling that would have named it.
     *
     * @param array<string, mixed> $selection
     */
    public function selectAgent(
        string $workspaceId,
        array $selection,
        ?string $idempotencyKey = null,
    ): mixed {
        self::requireUuid($workspaceId, 'workspaceId');
        return $this->client->request(
            'POST',
            Paths::fill(Paths::of('workspace_agent_selection'), 'workspace_id', $workspaceId),
            [],
            $selection,
            // Contract-required on this path. Caller value wins; otherwise
            // Client::request mints one.
            $idempotencyKey,
        );
    }

    /**
     * POST /api/workspaces/{workspace_id}/memory-selection.
     *
     * CORRECTED 2026-12-11: this sent PUT, and said PUT, through every
     * release to 0.1.0. The contract declares POST, and the gateway routes
     * only POST. Measured:
     *
     *   PUT  /api/workspaces/<uuid>/agent-selection -> 405 method not allowed
     *   POST /api/workspaces/<uuid>/agent-selection -> routed
     *
     * The 405 was especially hard to see from an application, because it
     * comes back in the edge PROXY's envelope ({"code":405,...}) rather than
     * the gateway's eventium.error.v1 dialect, so it never reached the error
     * handling that would have named it.
     *
     * @param array<string, mixed> $selection
     */
    public function selectMemory(
        string $workspaceId,
        array $selection,
        ?string $idempotencyKey = null,
    ): mixed {
        self::requireUuid($workspaceId, 'workspaceId');
        return $this->client->request(
            'POST',
            Paths::fill(Paths::of('workspace_memory_selection'), 'workspace_id', $workspaceId),
            [],
            $selection,
            // Contract-required on this path. Caller value wins; otherwise
            // Client::request mints one.
            $idempotencyKey,
        );
    }
}

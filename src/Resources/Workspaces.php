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
     * PUT /api/workspaces/{workspace_id}/agent-selection.
     *
     * @param array<string, mixed> $selection
     */
    public function selectAgent(string $workspaceId, array $selection): mixed
    {
        self::requireUuid($workspaceId, 'workspaceId');
        return $this->client->request(
            'PUT',
            Paths::fill(Paths::of('workspace_agent_selection'), 'workspace_id', $workspaceId),
            [],
            $selection,
        );
    }

    /**
     * PUT /api/workspaces/{workspace_id}/memory-selection.
     *
     * @param array<string, mixed> $selection
     */
    public function selectMemory(string $workspaceId, array $selection): mixed
    {
        self::requireUuid($workspaceId, 'workspaceId');
        return $this->client->request(
            'PUT',
            Paths::fill(Paths::of('workspace_memory_selection'), 'workspace_id', $workspaceId),
            [],
            $selection,
        );
    }
}

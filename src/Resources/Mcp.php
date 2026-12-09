<?php

/**
 * MCP tools.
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

final class Mcp extends Resource
{
    /** @return list<mixed> */
    public function listTools(): array
    {
        return Page::items($this->client->request('GET', Paths::of('mcp_tools')));
    }

    /** POST /api/mcp/tools/install */
    public function installTool(string $tool, ?string $scope = null): mixed
    {
        self::requireText($tool, 'tool');
        $body = ['tool' => $tool];
        if ($scope !== null && $scope !== '') {
            $body['scope'] = $scope;
        }
        return $this->client->request('POST', Paths::of('mcp_tools_install'), [], $body);
    }

    /**
     * POST /api/mcp/tools/invoke.
     *
     * @param array<string, mixed> $arguments
     */
    public function invokeTool(string $tool, array $arguments): mixed
    {
        self::requireText($tool, 'tool');
        return $this->client->request(
            'POST',
            Paths::of('mcp_tools_invoke'),
            [],
            ['tool' => $tool, 'arguments' => $arguments],
        );
    }
}

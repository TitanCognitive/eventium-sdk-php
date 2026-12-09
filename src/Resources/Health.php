<?php

/**
 * Liveness and dependency status. No credential required.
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

final class Health extends Resource
{
    /** GET /api/health */
    public function check(): mixed
    {
        return $this->client->request('GET', Paths::of('health'));
    }

    /** GET /api/health/deps */
    public function dependencies(): mixed
    {
        return $this->client->request('GET', Paths::of('health_deps'));
    }

    /**
     * Whether the gateway reported healthy.
     *
     * /api/health has answered both {"status":"ok"} and {"ok":true} across
     * releases, so both are accepted and anything else reads as not healthy
     * rather than being guessed at.
     */
    public static function isOk(mixed $health): bool
    {
        return Page::healthIsOk($health);
    }
}

<?php

/**
 * Public configuration. No credential required.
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

final class Platform extends Resource
{
    /** GET /api/public-config */
    public function config(): mixed
    {
        return $this->client->request('GET', Paths::of('public_config'));
    }
}

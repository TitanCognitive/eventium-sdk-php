<?php

/**
 * Media uploads.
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

final class Media extends Resource
{
    /**
     * POST /api/media/uploads/init.
     *
     * @param array<string, mixed> $descriptor
     */
    public function initUpload(array $descriptor, ?string $idempotencyKey = null): mixed
    {
        return $this->client->request(
            'POST',
            Paths::of('media_uploads_init'),
            [],
            $descriptor,
            $idempotencyKey,
        );
    }
}

<?php

/**
 * Document ingestion.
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

final class Documents extends Resource
{
    /**
     * POST /api/documents/ingest. Supply content or url.
     *
     * @param array<string, mixed> $document
     */
    public function ingest(array $document): mixed
    {
        if (!isset($document['content']) && !isset($document['url'])) {
            throw new ArgumentException('Document ingestion needs content or url.');
        }
        return $this->client->request('POST', Paths::of('documents_ingest'), [], $document);
    }
}

<?php

/**
 * Listings and installation.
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

final class Marketplace extends Resource
{
    /** @return list<mixed> */
    public function listings(): array
    {
        return Page::items($this->client->request('GET', Paths::of('marketplace_listings')));
    }

    /**
     * POST /api/marketplace/listings.
     *
     * @param array<string, mixed> $listing
     */
    public function createListing(array $listing): mixed
    {
        return $this->client->request('POST', Paths::of('marketplace_listings'), [], $listing);
    }

    /**
     * POST /api/marketplace/listings/{listing_id}/install.
     *
     * @param array<string, mixed>|null $options
     */
    public function install(string $listingId, ?array $options = null): mixed
    {
        self::requireText($listingId, 'listingId');
        return $this->client->request(
            'POST',
            Paths::fill(Paths::of('marketplace_install'), 'listing_id', $listingId),
            [],
            $options,
        );
    }
}

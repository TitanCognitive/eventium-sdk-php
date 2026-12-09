<?php

/**
 * Installable skills.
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

final class Skills extends Resource
{
    /** @return list<mixed> */
    public function list(): array
    {
        return Page::items($this->client->request('GET', Paths::of('skills')));
    }

    /** POST /api/skills/install */
    public function install(string $skill, ?string $scope = null): mixed
    {
        self::requireText($skill, 'skill');
        $body = ['skill' => $skill];
        if ($scope !== null && $scope !== '') {
            $body['scope'] = $scope;
        }
        return $this->client->request('POST', Paths::of('skills_install'), [], $body);
    }
}

<?php

/**
 * A redirect was refused.
 *
 * Following it would have sent the credential to a host the caller never
 * named.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Eventium;

final class RedirectException extends EventiumException
{
    public function __construct(public readonly string $location)
    {
        parent::__construct(sprintf('Refused a redirect to %s.', $location));
    }
}

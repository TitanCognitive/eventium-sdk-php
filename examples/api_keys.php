<?php

/**
 * List the API keys this credential can see.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 *     EVENTIUM_API_KEY=evk_... php examples/api_keys.php
 *
 * Note what this does NOT do: it never reads the response "keys" property
 * by name. ApiKeys::list goes through Page::items, which knows every
 * collection key the gateway uses. Reaching past it is how SDK-DEFECT-01
 * happened.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Eventium\Client;
use Eventium\EventiumException;
use Eventium\Page;

$client = Client::fromEnvironment();

// Whether a credential is CONFIGURED, not whether it is accepted. Failing
// here gives a usable message instead of a 401 to decode.
if (!$client->isAuthenticated()) {
    fwrite(STDERR, "No credential. Set EVENTIUM_API_KEY or EVENTIUM_BEARER_TOKEN.\n");
    exit(2);
}

try {
    $keys = $client->apiKeys()->list();
} catch (EventiumException $exception) {
    fwrite(STDERR, 'GET /api/api-keys: ' . $exception->getMessage() . "\n");
    exit(1);
}

printf("%d key%s\n", count($keys), count($keys) === 1 ? '' : 's');
foreach ($keys as $key) {
    // The secret is returned once, at creation, and never again -- so there
    // is nothing here to redact.
    printf(
        "  %-28s %-24s %s\n",
        Page::field($key, 'id', '(no id)'),
        Page::field($key, 'name', '(unnamed)'),
        Page::field($key, 'created_at', ''),
    );
}

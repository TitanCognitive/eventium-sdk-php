<?php

/**
 * Is the gateway reachable, and what does this build implement?
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 *     php examples/health.php
 *
 * The smallest complete program: /api/health needs no credential, so this
 * runs against a stock install with nothing configured. Set
 * EVENTIUM_BASE_URL to point somewhere other than the public gateway.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Eventium\Client;
use Eventium\EventiumException;
use Eventium\Page;

$client = Client::fromEnvironment();

printf(
    "eventium %s, contract %s\ngateway: %s\n",
    Client::VERSION,
    $client->contractVersion(),
    $client->baseUrl(),
);

try {
    $health = $client->health()->check();
} catch (EventiumException $exception) {
    fwrite(STDERR, 'GET /api/health: ' . $exception->getMessage() . "\n");
    exit(1);
}

// Not "the call returned". A 200 says the gateway answered, not that it is
// well; the body says that, and it has used two shapes across releases --
// which is why this is a function and not a field read.
if (Page::healthIsOk($health)) {
    echo "health: ok\n";
    exit(0);
}
echo "health: NOT ok\n" . json_encode($health, JSON_PRETTY_PRINT) . "\n";
exit(1);

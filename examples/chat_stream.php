<?php

/**
 * Stream one chat turn and print it as it arrives.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 *     EVENTIUM_API_KEY=evk_... php examples/chat_stream.php "what can you do?"
 *
 * The thing worth copying is the end. /api/chat/stream sends its 200 before
 * the first token exists, so a failure arrives INSIDE the stream and a turn
 * that was cut off looks exactly like one that finished. Checking the HTTP
 * status reports a failed turn as a success with no content.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Eventium\Client;
use Eventium\EventiumException;
use Eventium\StreamException;

$message = $argv[1] ?? 'Hello.';
$client = Client::fromEnvironment();

if (!$client->isAuthenticated()) {
    fwrite(STDERR, "No credential. Set EVENTIUM_API_KEY or EVENTIUM_BEARER_TOKEN.\n");
    exit(2);
}

try {
    // threadId, workspaceId and lastEventId are all optional. Passing a
    // lastEventId RESUMES an interrupted turn instead of re-running it.
    $stream = $client->chat()->stream($message);
} catch (EventiumException $exception) {
    fwrite(STDERR, 'POST /api/chat/stream: ' . $exception->getMessage() . "\n");
    exit(1);
}

try {
    foreach ($stream->events() as $event) {
        echo $event->text();
        flush();
    }
} catch (StreamException $exception) {
    // Includes an in-stream error event and a stream that stopped early --
    // both arrive long after the 200.
    echo "\n";
    fwrite(STDERR, 'stream: ' . $exception->getMessage() . "\n");
    exit(1);
}
echo "\n";

// Ending without an exception is still not the same as the turn having
// finished, so this is checked explicitly.
if (!$stream->completed()) {
    fwrite(STDERR, sprintf(
        "warning: the stream ended without its terminal event; the answer above "
        . "is incomplete. Resume from last_event_id=%s\n",
        $stream->lastEventId(),
    ));
    exit(1);
}
if ($stream->requestId() !== '') {
    fwrite(STDERR, 'request_id=' . $stream->requestId() . "\n");
}

<?php

/**
 * Stream one chat turn and print it as it arrives.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 *     EVENTIUM_API_KEY=evk_... php examples/chat_stream.php "what can you do?"
 *
 * TWO things worth copying here.
 *
 * The flow: a turn needs a THREAD. This example created none and streamed
 * with no thread_id through 0.1.0, which built a request the gateway rejects
 * with 422. Create the thread, then stream against its id.
 *
 * And the end. /api/chat/stream sends its 200 before the first token exists,
 * so a failure arrives INSIDE the stream and a turn that was cut off looks
 * exactly like one that finished. Checking the HTTP status reports a failed
 * turn as a success with no content.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Eventium\Client;
use Eventium\EventiumException;
use Eventium\Resources\Resource;
use Eventium\StreamException;

$message = $argv[1] ?? 'Hello.';
$client = Client::fromEnvironment();

if (!$client->isAuthenticated()) {
    fwrite(STDERR, "No credential. Set EVENTIUM_API_KEY or EVENTIUM_BEARER_TOKEN.\n");
    exit(2);
}

// A turn belongs to a thread, so the thread comes first. There is no
// documented operation that streams without one.
try {
    $thread = $client->chat()->createThread();
} catch (EventiumException $exception) {
    fwrite(STDERR, 'POST /api/chat/threads: ' . $exception->getMessage() . "\n");
    exit(1);
}
// Chat::threadIdFrom, NOT $thread['id']. The 201 answers
// {"schema_version":"1.0","thread":{...,"id":"<uuid>"}}, so reading the top
// level returns NULL from a successful create -- the java and kotlin SDKs
// shipped exactly that, handing back a null id on every success.
$threadId = \Eventium\Resources\Chat::threadIdFrom($thread);
if ($threadId === '') {
    fwrite(STDERR, "POST /api/chat/threads returned no thread id.\n");
    exit(1);
}
fwrite(STDERR, 'thread=' . $threadId . "\n");

// Minted here rather than inside the SDK, because RESUMING needs the SAME
// value: an unknown client_request_id on reconnect makes the server dispatch
// a SECOND execution instead of re-attaching to the first, which is a silent
// duplicate run rather than a visible error. A value you never saw cannot be
// deliberately re-sent, so a resumable caller keeps its own.
$clientRequestId = Resource::newUuid();

try {
    // $mode is auto, write or rule -- a DIFFERENT enum from createThread's
    // single/multi. Passing a $lastEventId RESUMES an interrupted turn
    // instead of re-running it; pass the same $clientRequestId with it.
    $stream = $client->chat()->stream(
        $message,
        $threadId,
        null,
        null,
        'auto',
        $clientRequestId,
    );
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
        . "is incomplete. Resume from last_event_id=%s, re-sending "
        . "client_request_id=%s -- a NEW one would start a second execution "
        . "rather than re-attach to this turn.\n",
        $stream->lastEventId(),
        $clientRequestId,
    ));
    exit(1);
}
if ($stream->requestId() !== '') {
    fwrite(STDERR, 'request_id=' . $stream->requestId() . "\n");
}

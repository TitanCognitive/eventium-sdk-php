# Eventium PHP SDK

The official PHP client for the [Eventium API](https://api.eventium.ai).

```php
<?php

require 'vendor/autoload.php';

use Eventium\Client;
use Eventium\Page;

$client = Client::fromEnvironment();          // EVENTIUM_API_KEY

foreach ($client->me()->scopes() as $scope) {
    echo Page::field($scope, 'kind'), ' ', Page::field($scope, 'id'), "\n";
}
```

PHP 8.1 or newer. **Zero runtime dependencies** — transport is `ext-curl`,
JSON is `ext-json`, and both ship with PHP.

---

## Installing

```bash
composer require eventium/sdk
```

See [packagist.org/packages/eventium/sdk](https://packagist.org/packages/eventium/sdk)
for the versions currently available. `0.1.x` is pre-release: the API may
change before `1.0`.

## What this covers

One method per operation in the **published** Eventium developer contract,
a byte-identical copy of which ships in the package so `Contract::version()`
needs no network call. Operations the platform implements but does not
publish are deliberately absent: an undocumented route carries no
compatibility guarantee, and a client that called one would break its users
on a deployment they could not see.

| Namespace | Operations |
|---|---|
| `$client->health()` | `check`, `dependencies`, `isOk` |
| `$client->platform()` | `config` |
| `$client->me()` | `scopes`, `capabilities`, `verifyCredential`, `allows` |
| `$client->apiKeys()` | `list`, `create`, `delete` |
| `$client->webhooks()` | `eventTypes`, `listEndpoints`, `createEndpoint`, `updateEndpoint`, `deleteEndpoint`, `deliveries`, `sendTest` |
| `$client->chat()` | `listThreads`, `createThread`, `stream` |
| `$client->mcp()` | `listTools`, `installTool`, `invokeTool` |
| `$client->skills()` | `list`, `install` |
| `$client->marketplace()` | `listings`, `createListing`, `install` |
| `$client->documents()` | `ingest` |
| `$client->media()` | `initUpload` |
| `$client->workspaces()` | `selectAgent`, `selectMemory` |

There is **no `projects()` namespace**, because the published contract has
no projects collection. `$client->me()->scopes()` is the discovery
operation.

`$client->request()` is public for the same reason: an operation added to
the contract after this release stays reachable without waiting for a new
version.

## Reading a response

Responses decode to PHP arrays rather than model classes. The gateway's
published schemas do not type every field, and a model that silently drops
what it does not know is worse than an array you can see all of.

```php
$page = $client->request('GET', '/api/api-keys');
foreach (Page::items($page) as $item) {
    echo Page::field($item, 'id'), "\n";
}
```

**Never read a collection by name.** `GET /api/api-keys` returns its items
under `keys`, while others use `items`, `data`, `endpoints` and more — so a
caller that hardcodes one is correct for one endpoint and silently empty for
the rest. `Page::items` knows all of them.

## Errors

```php
use Eventium\ApiException;

try {
    $keys = $client->apiKeys()->list();
} catch (ApiException $exception) {
    if ($exception->status === 401) {
        // credential rejected
    }
    echo $exception->errorCode, ' ', $exception->requestId, "\n";
}
```

The gateway speaks three error dialects and documents one. The contract
describes `eventium.error.v1`; the credential layer answers before any
handler runs with a flat `{"error": "..."}` — every 401 looks like this —
and an unrouted path returns the framework's `{"code": 405, "message": ...}`.
All three normalise to `ApiException`, so an auth failure is not reported as
"unknown error".

**Read `$retryable` together with `$retryableStated`.** The gateway answers
`503` for a permanently closed entitlement gate as well as for a transient
failure. `$retryableStated` is `true` only when the *server* said so.

## Timeouts and retries

Separate connect, request and stream timeouts, because a streamed turn is
legitimately long while a connect that takes as long is broken.

Retries use **full jitter** — uniform over `[0, capped exponential]`, not
`half + jitter`, which leaves every client waking in the same half of the
window. `Retry-After` is honoured and capped.

A **non-idempotent** request without an idempotency key is **not** replayed
on a transient failure unless the server itself said `retryable: true`: it
may already have been applied, and a silent duplicate is worse than a
visible error.

### Idempotency-Key

Every request that is not `GET`, `HEAD` or `OPTIONS` carries an
`Idempotency-Key`. One is minted per logical call and re-sent across the
SDK's own retries; pass your own to any write method if you need a retry to
be safe across process boundaries, because a key you never saw cannot be
deliberately re-sent. A caller-supplied value always wins over the minted
one.

This is not optional politeness: measured against the deployed gateway on
2026-12-11, `POST /api/chat/threads` without the header answers `422
VALIDATION_FAILED` with `details.field = "Idempotency-Key"`, and `201` with
it. The header is sent on **every** non-safe request rather than only on the
five operations the contract marks it required on, because the gateway
enforces it considerably more widely than the contract declares it.

A **minted** key deliberately does *not* make a non-idempotent request
auto-retryable — only a key **you** supplied does. Otherwise every `POST` on
every path would silently become replayable, including paths where there is
no evidence the server keeps a claim to deduplicate against.

## Streaming chat

`/api/chat/stream` is NDJSON, not SSE, and it carries failures *inside* a
200: the status is sent before the first token exists.

A turn belongs to a **thread**, so the thread comes first. `$threadId` is a
required argument; through `0.1.0` it was optional, and the one-argument call
this README used to print built a request the gateway rejects with `422`.

```php
$thread = $client->chat()->createThread();

// Keep your own client_request_id if you intend to resume. See below.
$clientRequestId = \Eventium\Resources\Resource::newUuid();

$stream = $client->chat()->stream(
    'hello',
    // NOT $thread['id']: the 201 wraps the thread in
    // {"schema_version":"1.0","thread":{...}}, so the top level has no `id`.
    \Eventium\Resources\Chat::threadIdFrom($thread),
    null,            // workspaceId
    null,            // lastEventId
    'auto',          // mode: auto, write or rule
    $clientRequestId,
);

foreach ($stream->events() as $event) {
    echo $event->text();
}

if (!$stream->completed()) {
    // The connection stopped; the turn did not finish.
    fwrite(STDERR, "resume from {$stream->lastEventId()}\n");
}
```

`$mode` here is `auto`, `write` or `rule` — a **different** closed set from
`createThread`'s `single`/`multi`.

### Resuming sends the SAME client_request_id

When you resume with a `lastEventId`, pass the **same** `clientRequestId` you
used for the original turn. The gateway uses that value to decide whether an
arriving request is a new turn or a reconnect to one already running, so a
reconnect carrying an unknown value makes the server **dispatch a second
execution** instead of re-attaching to the first. That is a silent duplicate
run, not a visible error — which is why a caller that intends to resume mints
the id itself rather than letting the SDK mint one it never sees.

`events()` throws `StreamException` for an in-stream `error` event, for
events out of sequence, and for a stream that ended without its terminal
`done`. After a clean loop, `completed()` is what separates "the turn
finished" from "the connection stopped".

The event payload lives under `data` (`data.delta`, then `data.text`, then
`data.content`). The envelope is observed behaviour: the contract types this
operation as `application/x-ndjson` with no schema.

## Authentication

`Client::fromEnvironment()` reads `EVENTIUM_API_KEY`,
`EVENTIUM_BEARER_TOKEN` and `EVENTIUM_BASE_URL`.

Four refusals, all from the constructor before any request exists: a
credential over plaintext outside loopback; an API key *and* a bearer token
together; a credential in the URL's userinfo; and `Authorization` or
`X-Api-Key` supplied through `defaultHeaders`, which would bypass the first
three.

`Cookie` is **not** refused — a session cookie against a development gateway
is legitimate. Every official SDK refuses the same two and no more.

`$client->isAuthenticated()` reports whether a credential is **configured**,
not whether it is **accepted**. `$client->me()->verifyCredential()` is the
cheap way to ask, and returns `false` only for a genuine 401 — any other
failure throws, because "the gateway is down" and "your key is wrong" are
different answers.

## Logging and secrets

`Options::$logger` takes a callable. **No header value is ever logged**,
secret or not. The URL is logged in full, so do not put a secret in a query
parameter.

`Client::__debugInfo()` is implemented, so `var_dump($client)` shows a
masked credential rather than the key. PHP exposes every property to
`var_dump` and `print_r`, so without it a client dumped while debugging
something else prints the key in full.

## Examples

| File | Shows |
|---|---|
| [`examples/health.php`](examples/health.php) | The smallest complete program; no credential required |
| [`examples/api_keys.php`](examples/api_keys.php) | Reading a paged collection through `Page::items` |
| [`examples/chat_stream.php`](examples/chat_stream.php) | NDJSON streaming, and how a 200 can still be a failed turn |

Each one is **run as a subprocess by the test suite**, against a scripted
gateway, with the output and exit status asserted and both streams checked
for the credential. An example that only compiles is an example that has
already drifted.

## Development

```bash
composer install
composer test          # or ./vendor/bin/phpunit
```

76 tests, 1,304 assertions. The transport tests run PHP's built-in server on
a real loopback port and reach it through the same curl path used in
production, because a stubbed transport would test the stub.

The test bootstrap falls back to its own PSR-4 loader when `vendor/` is
absent, so the suite can run with nothing but PHP and a PHPUnit phar — an
SDK whose tests only run after a successful dependency fetch is one whose
tests do not run when you most need them to.

## Changelog and support

Release notes are in [CHANGELOG.md](CHANGELOG.md), which ships in the
package. There is no published changelog page, so the file in the
distribution is the one to read.

Support and contact: <https://www.eventium.ai/contact>. Documentation:
<https://developer.eventium.ai/sdks/>.

## License

Apache-2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).

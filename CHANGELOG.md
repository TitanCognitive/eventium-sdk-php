# Changelog

All notable changes to `eventium/sdk`.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

Nothing yet.

## [0.1.6] - 2026-12-11

### Fixed

Both headline chat operations were unusable against the deployed service,
and the test suite certified them. Measured against production on
2026-12-11, not reasoned about:

```
POST /api/chat/threads   no Idempotency-Key -> 422 VALIDATION_FAILED,
                         details.field = "Idempotency-Key"
                         with the header    -> 201, thread created
POST /api/chat/stream    {"message":"<str>"} -> 422 "message must be an object."
PUT  /api/workspaces/<uuid>/agent-selection  -> 405 method not allowed
POST /api/workspaces/<uuid>/agent-selection  -> routed
```

- **`Idempotency-Key` is now sent on every non-safe request.** It was sent on
  none. The omission was a documented decision resting on a false premise —
  the comment in `Resources/Chat.php` read *"No Idempotency-Key is sent,
  matching every other official SDK: the idempotency here is the gateway's,
  and an operation that retries in one language and not another is a
  portability trap."* The reasoning was coherent; the gateway requires the
  header regardless, and without it `POST /api/chat/threads` cannot succeed
  in any language. That comment is replaced rather than deleted, because a
  false claim sitting next to corrected behaviour is worse than no comment.

  The key is minted **once per logical call** and re-sent across the SDK's own
  retries, so a retried write is deduplicated server-side rather than applied
  twice. That *resolves* the portability objection instead of overriding it: a
  key stable for the call makes a retry safe in every language, so doing it
  everywhere removes the asymmetry rather than creating one.

  It is sent on every non-safe method rather than only the five operations the
  contract marks required, because the contract **understates** the
  requirement: the gateway's `IdempotencyService::claim()` takes
  `required: bool = True` and is called from dozens of handlers across chat,
  media, assets, resources, marketplace and the guest runtime. An SDK
  implementing the contract exactly would still be refused on paths the
  contract does not mark, and would break again the day a handler is added.
  The product's own web client takes the same approach and does not consult
  the contract at all.

- **A minted key does not change retry eligibility.** Automatic replay of a
  non-idempotent request still requires a **caller-supplied** key or the
  server's own `retryable: true`. Had the minted key satisfied that rule, the
  SDK would have begun auto-retrying writes on every path — including those
  where there is no evidence the server keeps a claim to deduplicate against,
  making the "safe replay" a genuine duplicate write. The observable retry
  behaviour of this SDK is therefore **unchanged** by this release; only the
  header changed.

- **`chat()->stream()` sends the body the operation actually requires:**
  `schema_version`, `thread_id`, `client_request_id`, `message` as an **object**
  whose `id` is a UUID, and `mode`. `message.id` is required by the server but
  is **not surfaced at the top level of the published schema**, so a reader of
  the contract alone would not know to send it. `mode` is `auto`, `write` or
  `rule` — a *different* closed enum from thread creation's `single`/`multi`.

- **`$threadId` is now a required argument of `stream()`.** It was optional,
  which made the one-argument call printed in this SDK's own README construct
  a request that cannot succeed.

- **`workspaces()->selectAgent()` and `selectMemory()` send `POST`, not `PUT`.**
  Both the code and its doc comments said `PUT`; the contract declares `POST`
  and the gateway routes only `POST`. The `405` was unusually hard to see from
  an application, because it returns in the edge **proxy's** envelope
  (`{"code":405,...}`) rather than the gateway's `eventium.error.v1` dialect, so
  it never reached the error handling that would have named it.

- A stale assertion in `ExamplesTest` expected `contract 2026-08-11` and had
  been failing since the contract was re-pinned to `2026-12-09.3`. It now
  derives the expected value from the pinned document, so a re-pin cannot
  break it again.

- **A third defect, which only appears once the first is fixed: the response
  envelope was never unwrapped.** `POST /api/chat/threads` answers
  `{"schema_version":"1.0","thread":{...,"id":"<uuid>"}}`, and this SDK's own streaming example read
  `id` off the **outer** object — so every successful create yielded no id at
  all. Nothing threw, so nothing reported it. The java and kotlin SDKs shipped
  exactly this.

  It was **masked by the missing header**: the call 422'd, so the response path
  was never reached. A parsing bug cannot be found on a request that never
  succeeds, which is why fixing the header revealed this one. New
  ``Chat::threadFrom()` and `Chat::threadIdFrom()`` accept **both** shapes — the contract declares no schema for
  that 201, so it cannot adjudicate which is canonical, and several fixtures
  return it flat.

- `createThread` now sends `schema_version: "1.0"`, which the contract pins and
  which is deliberately not a caller argument.

- `message.content` is bounded client-side at **10000 characters after
  trimming**, the limit the handler enforces, so an over-long message is a
  sentence naming the limit rather than a `422`. Tested **at** the bound as
  well as past it, because an off-by-one there would refuse a message the
  server accepts — the SDK inventing a limit of its own.

- `mode` is validated client-side against `auto`/`write`/`rule` and refused
  **before any request is sent**, with a test asserting zero requests reached
  the wire. It is **optional server-side** and defaults to `auto` there, so the
  client defaults it and sends it rather than demanding it: a caller omitting
  it is fine.

### Changed — the test gateway now enforces the contract

This is the substantive change, because the defects above are not interesting
on their own: **eleven green SDK suites certified them through four releases.**

`tests/server/router.php` replayed a scripted response per request index and
inspected nothing — not the method, not the path, not the headers, not the
body. A mock that does not enforce the contract's required parameters
certifies conformance it never tested, and that is *worse* than having no
mock, because it produces evidence.

It now refuses what production refuses, with the refusal copied from the live
response rather than invented: `422`, `VALIDATION_FAILED`, the field named in
`details.field`. Two rules, deliberately different in kind:

1. **Contract-derived.** The required-header set is computed from the pinned
   `openapi.json` by **resolving `$ref`**. Every parameter in that document is
   declared through a `$ref`, so code that reads an operation's `parameters`
   list inline sees objects with no `name`, no `in` and no `required` — it
   finds **zero** required headers and reports a clean result. That blindness
   is the mechanism by which this shipped. Hand-listing the five operations was
   rejected: a hand-listed set goes stale the first time the contract grows an
   operation, and goes stale silently.
2. **Unconditional.** A non-safe request must carry an `Idempotency-Key`
   whatever path it is on. This rule cannot be derived from the contract,
   because the contract understates it — so it is the one assertion written out
   by hand.

Proven by re-introducing the defect rather than assumed. Making
`Client::newIdempotencyKey()` return `''` and re-running the full suite:

| arm | failing tests of 94 |
|---|---|
| fixed SDK, contract-enforcing router | **0** |
| defect re-injected, contract-enforcing router | **15** |
| defect re-injected, **old permissive router** | **4** |

So the router guard accounts for **11 of the 15** detections — it catches the
omission on paths no test names explicitly, which is the whole point of
deriving the rule rather than listing cases. And the shipped `0.1.5` state,
which sent the header on *nothing*, was green on this suite apart from one
unrelated stale assertion: the old mock could not have caught this, by
construction.

One test asserted the header was **absent**
(`testAThreadCreateMintsAClientThreadIdNotAHeader`). It encoded the defect as
the expectation, so it would have failed this fix and passed the bug. It is
inverted, renamed, and carries a comment saying so.

This tree had ALREADY strengthened its version/changelog guard independently,
in 0.1.5 (`testTheVersionMatchesTheNewestChangelogEntry`), so nothing was
changed there. The identical weakness was found and fixed separately in the
`Eventium_SDK_Public` copy of this SDK, which is five releases behind and is
**not** the publication source.

The `exec ` prefix on the test server's `proc_open` command was **missing from
this tree** and is ported in from `Eventium_SDK_Public`. Without it
`proc_terminate()` signals the `sh -c` shell and the `php -S` grandchild
survives orphaned, with the suite already green — measured there as a CI step
that hung until a 30-minute timeout while two leaked servers outlived it. This
release adds a third server-spawning test class, which compounds that leak.

### Documentation

- The README's streaming example creates a thread and streams against its id,
  and the `chat_stream.php` example does the same.
- Both now state that **resuming requires re-sending the same
  `client_request_id`**: an unknown value on reconnect makes the server
  dispatch a second execution instead of re-attaching, which is a silent
  duplicate run rather than a visible error.

## [0.1.5] - 2026-12-11

### Fixed

- The README no longer claims the package is unavailable. It carried a
  frozen "not on Packagist yet" sentence while Packagist was already serving
  `v0.1.4`, and a test **asserted that sentence**, so the guard held the
  false statement in place. The README now points at
  `packagist.org/packages/eventium/sdk` for availability — a pointer cannot
  go stale — and the test refuses the old literal's return.
- `Client::VERSION` was still `0.1.0` in every release through `v0.1.4`, so
  the `User-Agent` reported `eventium-php/0.1.0` whatever you installed, and
  server-side telemetry could not distinguish the versions. It now tracks the
  release, and `testTheVersionMatchesTheNewestChangelogEntry` fails the suite
  if a release forgets the bump.
- This changelog had no entries for `0.1.1` through `0.1.4`. They are
  reconstructed below from the published tags.

## [0.1.4] - 2026-12-10

### Changed

- `Contract::version()` is derived from the embedded document instead of
  being a pinned literal, and the example test reads it rather than
  restating it.

## [0.1.3] - 2026-12-10

### Fixed

- The contract tests assert the version this artifact actually embeds,
  rather than a version it was expected to embed.

## [0.1.2] - 2026-12-10

### Changed

- The embedded contract is re-pinned to `2026-12-10.1`. That release of the
  document removes an internal branch name from a schema description; no
  path, operation or schema changed.

## [0.1.1] - 2026-12-09

### Changed

- The embedded contract is refreshed, and every collection key the gateway
  returns is recognised.

### Fixed

- `Resources\Chat` no longer declares a parameter the contract does not
  carry.

## [0.1.0] - 2026-11-12

Initial release. *(Historical note: this entry carried an availability claim
that later went stale. For what is actually installable, see
`packagist.org/packages/eventium/sdk` — a pointer cannot go out of date.)*

### Added

- A client for every operation in the published Eventium developer
  contract, across twelve namespaces, with the contract pinned at
  `2026-08-11` and shipped in the package.
- **Zero runtime dependencies.** Transport is ext-curl, JSON is ext-json.
- One exception hierarchy over the gateway's three wire dialects.
  `ApiException` carries `$errorCode`, `$retryable` and `$retryableStated`
  — the last of which records whether the *server* stated retryability or
  the SDK inferred it, because a 503 is returned both for a transient
  failure and for a permanently closed entitlement gate.
- NDJSON chat streaming as a `Generator`, with `Last-Event-ID` resumption,
  out-of-order detection, and a truncated-stream exception: a 200 is not a
  completed turn.
- Bounded, full-jitter retries that refuse to replay a non-idempotent
  request without an idempotency key or an explicit server statement.
- `__debugInfo()` on the client, so `var_dump` shows a masked credential
  rather than the key.

### Notes

- The contract-derived SDK-DEFECT-01 guard is present from the first
  commit, and the streaming payload is read from `data` — both of which
  earlier SDKs in this family got wrong.

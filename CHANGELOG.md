# Changelog

All notable changes to `eventium/sdk`.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

Nothing yet.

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

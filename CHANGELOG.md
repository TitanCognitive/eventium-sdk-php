# Changelog

All notable changes to `eventium/sdk`.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

Nothing yet.

## [0.1.0] - 2026-11-12

Initial release. **Not published to Packagist**; see the status note in the
README.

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

<?php

/**
 * A scripted gateway for the transport tests.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Run by PHP's built-in server, so the client reaches it over a real socket
 * through the same curl path it uses in production. A stubbed transport
 * would test the stub, and header construction, the retry rule and the
 * redirect refusal are all decided by what arrives on a socket.
 *
 * The script and the recorded requests live in script.json beside this
 * file, because the built-in server gives each request its own process and
 * there is no shared memory to put them in.
 *
 * ---------------------------------------------------------------------------
 * CONTRACT ENFORCEMENT, added 2026-12-11, and it is the point of this file.
 *
 * Until today this router replayed a scripted response per request index and
 * inspected NOTHING: not the method, not the path, not the headers, not the
 * body. The suite was green across every release while
 * POST /api/chat/threads answered 422 VALIDATION_FAILED against the real
 * service for want of an Idempotency-Key the SDK never sent. Eleven green
 * SDK suites certified that defect through four releases on exactly this
 * mechanism.
 *
 * A mock that does not enforce the contract's required parameters certifies
 * conformance it never tested, and that is WORSE than having no mock,
 * because it produces evidence. So this router now refuses a request the
 * deployed gateway would refuse, with the refusal copied from the live
 * response rather than invented: status 422, code VALIDATION_FAILED, the
 * offending field named in details.field.
 *
 * Two rules, and they are deliberately different in kind:
 *
 *   1. CONTRACT-DERIVED. The required-header set is computed from the pinned
 *      openapi.json by RESOLVING $ref. Every parameter in that document is
 *      declared through a $ref, so code that reads an operation's
 *      `parameters` list inline sees objects with no `name`, no `in` and no
 *      `required` -- it finds ZERO required headers and reports a clean
 *      result. That blindness is the mechanism by which this shipped, so
 *      resolving is not a nicety. Hand-listing the five operations was
 *      rejected: a hand-listed set goes stale the first time the contract
 *      grows an operation, and goes stale silently.
 *
 *   2. UNCONDITIONAL. A non-safe request (anything but GET/HEAD/OPTIONS)
 *      must carry an Idempotency-Key whatever path it is on. This rule
 *      cannot be derived from the contract, because the contract understates
 *      it: it declares the header required on five operations, while the
 *      gateway's IdempotencyService::claim() takes `required: bool = True`
 *      and is called from dozens of handlers. An SDK that implemented the
 *      contract exactly would still be refused on paths the contract does
 *      not mark, which is why the assertion the contract cannot express is
 *      written out by hand here -- and only here, for the rule itself, never
 *      for the per-operation set.
 */

declare(strict_types=1);

$path = __DIR__ . '/script.json';
$state = ['responses' => [], 'requests' => []];
$raw = @file_get_contents($path);
if (is_string($raw) && $raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $state = $decoded + $state;
    }
}

$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
    }
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
$target = (string) ($_SERVER['REQUEST_URI'] ?? '');

$index = count($state['requests']);
$state['requests'][] = [
    'method' => $method,
    'target' => $target,
    'headers' => $headers,
    'body' => (string) file_get_contents('php://input'),
];
file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);

/**
 * Follows a local $ref to the node it names.
 *
 * @param array<string, mixed> $document
 */
function eventium_resolve_ref(mixed $node, array $document, int $depth = 0): mixed
{
    while (is_array($node) && isset($node['$ref']) && $depth < 10) {
        $ref = $node['$ref'];
        $depth++;
        if (!is_string($ref) || !str_starts_with($ref, '#/')) {
            return $node;
        }
        $cursor = $document;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                return $node;
            }
            $cursor = $cursor[$part];
        }
        $node = $cursor;
    }
    return $node;
}

/**
 * (METHOD, templated path) -> the header names the contract REQUIRES.
 *
 * @return array<string, list<string>>
 */
function eventium_required_headers(): array
{
    $file = __DIR__ . '/../../contract/openapi.json';
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        // Loud, not silent. A guard that cannot read the contract it
        // enforces must not quietly degrade into the permissive router this
        // replaced -- that is precisely the failure being fixed.
        throw new RuntimeException(sprintf(
            'The test gateway cannot read the pinned contract at %s, so it '
            . 'cannot enforce required parameters. Refusing to run permissively.',
            $file,
        ));
    }
    $document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($document)) {
        throw new RuntimeException('The pinned contract is not a JSON object.');
    }

    $verbs = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];
    $out = [];
    foreach (($document['paths'] ?? []) as $templated => $item) {
        $item = eventium_resolve_ref($item, $document);
        if (!is_array($item)) {
            continue;
        }
        $shared = [];
        foreach (($item['parameters'] ?? []) as $parameter) {
            $shared[] = eventium_resolve_ref($parameter, $document);
        }
        foreach ($item as $verb => $operation) {
            if (!in_array(strtolower((string) $verb), $verbs, true)) {
                continue;
            }
            $operation = eventium_resolve_ref($operation, $document);
            if (!is_array($operation)) {
                continue;
            }
            $parameters = $shared;
            foreach (($operation['parameters'] ?? []) as $parameter) {
                $parameters[] = eventium_resolve_ref($parameter, $document);
            }
            $names = [];
            foreach ($parameters as $parameter) {
                if (
                    is_array($parameter)
                    && ($parameter['in'] ?? null) === 'header'
                    && ($parameter['required'] ?? false)
                    && is_string($parameter['name'] ?? null)
                ) {
                    $names[$parameter['name']] = true;
                }
            }
            if ($names !== []) {
                $keys = array_keys($names);
                sort($keys);
                $out[strtoupper((string) $verb) . ' ' . $templated] = $keys;
            }
        }
    }
    return $out;
}

/**
 * The templated contract path a concrete request path corresponds to.
 *
 * A literal match wins; otherwise a template whose non-placeholder segments
 * all match, so /api/api-keys/abc is checked against the requirements of
 * /api/api-keys/{key_id}.
 *
 * @param list<string> $templates
 */
function eventium_match_template(string $concrete, array $templates): ?string
{
    if (in_array($concrete, $templates, true)) {
        return $concrete;
    }
    $actual = explode('/', trim($concrete, '/'));
    foreach ($templates as $template) {
        $parts = explode('/', trim($template, '/'));
        if (count($parts) !== count($actual)) {
            continue;
        }
        $ok = true;
        foreach ($parts as $i => $part) {
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                continue;
            }
            if ($part !== $actual[$i]) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            return $template;
        }
    }
    return null;
}

/** The live 422, copied from the deployed gateway rather than invented. */
function eventium_refuse_missing_header(string $field): never
{
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => [
            'code' => 'VALIDATION_FAILED',
            'message' => $field . ' is required.',
            'retryable' => false,
            'details' => ['field' => $field],
        ],
    ], JSON_THROW_ON_ERROR);
    exit;
}

// A test may opt out, but it has to SAY SO in the script, by name, and the
// reason is recorded with it. Silence enforces.
$enforce = (bool) ($state['enforceContract'] ?? true);

if ($enforce) {
    $requestPath = parse_url($target, PHP_URL_PATH);
    $requestPath = is_string($requestPath) ? $requestPath : $target;

    // Rule 1: whatever the pinned contract requires for this operation.
    $required = eventium_required_headers();
    $templates = [];
    foreach (array_keys($required) as $key) {
        $templates[] = substr($key, strpos($key, ' ') + 1);
    }
    $templates = array_values(array_unique($templates));
    $template = eventium_match_template($requestPath, $templates);
    if ($template !== null) {
        foreach ($required[$method . ' ' . $template] ?? [] as $name) {
            if (trim($headers[strtolower($name)] ?? '') === '') {
                eventium_refuse_missing_header($name);
            }
        }
    }

    // Rule 2: the unconditional one, which the contract cannot express.
    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        if (trim($headers['idempotency-key'] ?? '') === '') {
            eventium_refuse_missing_header('Idempotency-Key');
        }
    }
}

$response = $state['responses'][$index] ?? ['status' => 500, 'body' => '{}'];

http_response_code((int) ($response['status'] ?? 500));
header('Content-Type: ' . ($response['contentType'] ?? 'application/json'));
foreach (($response['headers'] ?? []) as $name => $value) {
    header($name . ': ' . $value);
}
echo (string) ($response['body'] ?? '');

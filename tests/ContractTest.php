<?php

/**
 * The SDK is checked against the pinned contract, not against itself.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * testEveryContractCollectionKeyIsRecognised is the one that matters. It
 * DERIVES the required set of page collection keys from the document rather
 * than trusting Page::COLLECTION_KEYS to be complete, because that list
 * being trusted is exactly how SDK-DEFECT-01 happened: "keys" was missing
 * from it in all four SDKs that existed, the API-keys listing returned an
 * empty collection from a perfectly good response, and three green suites
 * certified the bug because every fixture had been written from the code
 * instead of from the contract.
 */

declare(strict_types=1);

namespace Eventium\Tests;

use Eventium\Contract;
use Eventium\Page;
use Eventium\Paths;
use Eventium\Redaction;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    /** How deep $ref chains are followed. A cycle must fail, not recurse. */
    private const MAX_REF_DEPTH = 8;

    /**
     * @param array<string, mixed> $root
     * @param array<string, mixed>|null $schema
     * @return array<string, mixed>|null
     */
    private static function resolve(array $root, ?array $schema, int $depth): ?array
    {
        if ($schema === null || $depth > self::MAX_REF_DEPTH) {
            return null;
        }
        $reference = $schema['$ref'] ?? null;
        $prefix = '#/components/schemas/';
        if (is_string($reference) && str_starts_with($reference, $prefix)) {
            $components = $root['components'] ?? null;
            $schemas = is_array($components) ? ($components['schemas'] ?? null) : null;
            $target = is_array($schemas) ? ($schemas[substr($reference, strlen($prefix))] ?? null) : null;
            return self::resolve($root, is_array($target) ? $target : null, $depth + 1);
        }
        return $schema;
    }

    /**
     * Every array-valued property of a 2xx response body in the contract.
     *
     * @return list<string>
     */
    private static function contractCollectionKeys(): array
    {
        $root = Contract::document();
        $found = [];

        $paths = $root['paths'] ?? [];
        if (!is_array($paths)) {
            return [];
        }
        foreach ($paths as $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach ($item as $operation) {
                if (!is_array($operation)) {
                    continue;
                }
                $responses = $operation['responses'] ?? null;
                if (!is_array($responses)) {
                    continue;
                }
                foreach ($responses as $status => $response) {
                    if (!str_starts_with((string) $status, '2') || !is_array($response)) {
                        continue;
                    }
                    $content = $response['content'] ?? null;
                    $media = is_array($content) ? ($content['application/json'] ?? null) : null;
                    $schema = is_array($media) ? ($media['schema'] ?? null) : null;
                    $resolved = self::resolve($root, is_array($schema) ? $schema : null, 0);
                    $properties = is_array($resolved) ? ($resolved['properties'] ?? null) : null;
                    if (!is_array($properties)) {
                        continue;
                    }
                    foreach ($properties as $name => $property) {
                        $resolvedProperty = self::resolve(
                            $root,
                            is_array($property) ? $property : null,
                            0,
                        );
                        if (is_array($resolvedProperty)
                            && ($resolvedProperty['type'] ?? null) === 'array'
                        ) {
                            $found[(string) $name] = true;
                        }
                    }
                }
            }
        }
        $keys = array_keys($found);
        sort($keys);
        return $keys;
    }

    public function testTheContractStillDeclaresCollectionsToFind(): void
    {
        // Guard the guard, asserted FIRST rather than relying on a
        // neighbouring test to notice. A derivation that silently stops
        // matching the document's shape requires nothing, and a requirement
        // of nothing is satisfied by anything -- which reads as green and
        // is worse than having no guard at all.
        $derived = self::contractCollectionKeys();
        self::assertGreaterThanOrEqual(
            5,
            count($derived),
            'The derivation found only ' . count($derived) . ' collection keys ('
            . implode(', ', $derived) . '); it has stopped matching the document '
            . 'shape, so the guard below would require nothing.',
        );
        self::assertContains(
            'keys',
            $derived,
            'The contract declares the API-keys listing with a `keys` array; a '
            . 'derivation that cannot see it cannot protect against SDK-DEFECT-01.',
        );
    }

    public function testEveryContractCollectionKeyIsRecognised(): void
    {
        $derived = self::contractCollectionKeys();
        self::assertNotEmpty($derived);

        $missing = array_values(array_diff($derived, Page::COLLECTION_KEYS));
        self::assertSame(
            [],
            $missing,
            'The page reader does not recognise ' . implode(', ', $missing)
            . ', so those operations would return an empty collection from a '
            . 'successful response. Append them to COLLECTION_KEYS -- append, '
            . 'never insert, because precedence is observable for a response '
            . 'carrying two.',
        );
    }

    public function testTheRecognisedSetIsASupersetNotAnEqualSet(): void
    {
        // Deliberately NOT equality. Several entries are observed gateway
        // behaviour the contract does not type, and tightening this would
        // delete tolerance the SDK needs.
        self::assertGreaterThan(
            count(self::contractCollectionKeys()),
            count(Page::COLLECTION_KEYS),
        );
    }

    public function testTheApiKeysCollectionIsReadByCount(): void
    {
        // The defect returned an EMPTY collection rather than a wrong one,
        // so the assertion is on the count. Checking items[0]["id"] cannot
        // tell "empty" from "absent".
        $page = ['keys' => [['id' => 'k1'], ['id' => 'k2']]];
        self::assertCount(2, Page::items($page));
        self::assertSame('k1', Page::field(Page::items($page)[0], 'id'));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function nonPageBodies(): iterable
    {
        // "keys" is an ordinary English word.
        yield 'scalar' => [['keys' => 'piano']];
        yield 'object' => [['keys' => ['a' => 1]]];
        yield 'null' => [['keys' => null]];
        yield 'unrelated' => [['unrelated' => 1]];
    }

    /** @dataProvider nonPageBodies */
    public function testANonArrayValueIsNotMistakenForAPage(mixed $body): void
    {
        self::assertSame([], Page::items($body));
    }

    public function testKeysHasTheLowestPrecedence(): void
    {
        // Appended, not inserted: a response carrying both resolves exactly
        // as it did before "keys" existed.
        self::assertCount(1, Page::items(['items' => [1], 'keys' => [1, 2, 3]]));
    }

    public function testEveryPathIsPublished(): void
    {
        self::assertNotEmpty(Paths::ALL);
        foreach (Paths::ALL as $name => $template) {
            self::assertTrue(
                Contract::publishes($template),
                sprintf('%s -> %s is not in the published contract.', $name, $template),
            );
        }
    }

    public function testTheContractPublishesThirtyFourPaths(): void
    {
        // 37 since 2026-12-02: the contract grew to 37 paths / 42 operations on 2026-12-02 (Developer Agent Gateway)
        self::assertCount(37, Contract::paths());
        self::assertSame('2026-12-10.1', Contract::version());
    }

    public function testNoProjectsOperationIsClaimed(): void
    {
        $published = Contract::paths();
        self::assertNotEmpty($published, 'No paths parsed; this assertion would be vacuous.');
        foreach ($published as $path) {
            self::assertStringNotContainsString('project', $path);
        }
        foreach (Paths::ALL as $template) {
            self::assertStringNotContainsString('/projects', $template);
        }
    }

    public function testPathTableMatchesPythonSdk(): void
    {
        // The cross-language check: the path tables must not diverge.
        // Parsed out of the Python source rather than copied, so a change
        // there that is not mirrored here fails rather than drifting.
        $source = self::pythonSource('resources/_shared.py');

        $marker = strpos($source, 'PATHS: Dict[str, str] = {');
        self::assertNotFalse($marker, 'The Python PATHS table moved.');

        // Terminate on a "}" in the first column, not the first "}" in the
        // text: several values contain a {placeholder}.
        $lines = explode("\n", substr($source, $marker));
        array_shift($lines);
        $python = [];
        foreach ($lines as $line) {
            if ($line === '}') {
                break;
            }
            if (preg_match('/^\s*"([^"]+)":\s*"([^"]+)",?\s*$/', $line, $match) === 1) {
                $python[$match[1]] = $match[2];
            }
        }

        self::assertGreaterThanOrEqual(
            20,
            count($python),
            'Parsed only ' . count($python) . ' entries from the Python table; the '
            . 'parser is broken, not the tables.',
        );
        self::assertSame($python, Paths::ALL, 'The path tables have diverged.');
    }

    public function testRedactionListMatchesPythonSdk(): void
    {
        // Requirement 5: the SDKs redact using the SAME name lists. A value
        // redacted in one language and not another is a leak that depends
        // on which client someone happened to use.
        $source = self::pythonSource('_redaction.py');

        $marker = strpos($source, 'SECRET_BODY_KEYS = frozenset(');
        self::assertNotFalse($marker, 'SECRET_BODY_KEYS moved in the Python source.');
        $literal = substr($source, $marker);
        $literal = substr($literal, 0, (int) strpos($literal, ')'));

        $python = [];
        foreach (explode("\n", $literal) as $line) {
            $line = rtrim(trim($line), ',');
            if (str_starts_with($line, '"')) {
                $python[] = trim($line, '"');
            }
        }

        self::assertGreaterThanOrEqual(
            5,
            count($python),
            'Parsed only ' . count($python) . ' names; the parser is broken, not the lists.',
        );
        sort($python);
        $ours = Redaction::SECRET_BODY_KEYS;
        sort($ours);
        self::assertSame($python, $ours, 'The redaction lists have diverged.');
    }
    /**
     * The Python SDK source a parity check reads, or a skip.
     *
     * The skip is correct for a standalone package -- a published tarball
     * has no sibling Python SDK and must still be testable. It is WRONG for
     * a verification run, where a silently skipped parity check reports
     * green while the two path tables have diverged. A skipped test and a
     * passing one are indistinguishable in a summary line.
     *
     * So set EVENTIUM_SDK_PARITY_REQUIRED=1 and the skip becomes a failure.
     * The repository suite runs with it set; the package tarball does not.
     */
    private static function pythonSource(string $relative): string
    {
        $path = __DIR__ . '/../../python/src/eventium/' . $relative;
        $source = @file_get_contents($path);
        if (is_string($source) && $source !== '') {
            return $source;
        }

        $required = getenv('EVENTIUM_SDK_PARITY_REQUIRED');
        if (is_string($required) && $required !== '' && $required !== '0') {
            self::fail(sprintf(
                'EVENTIUM_SDK_PARITY_REQUIRED is set, but the Python SDK source %s '
                . 'could not be read. The cross-language check did not run, and a '
                . 'check that did not run has not said the tables agree.',
                $relative,
            ));
        }

        self::markTestSkipped(sprintf(
            'The Python SDK source (%s) is not present. Set '
            . 'EVENTIUM_SDK_PARITY_REQUIRED=1 to make this a failure instead.',
            $relative,
        ));
    }
}

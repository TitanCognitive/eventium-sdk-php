<?php

/**
 * Package metadata, and the rule that every published URL must be real.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * This file exists because of a mistake this SDK family already made. The
 * first cut of the Python and TypeScript packages shipped three URLs that
 * did not exist -- `/support/`, `/sdks/python/` and
 * `/sdks/python/changelog/` -- and an author address nobody had fetched.
 *
 * Packagist publishes whatever composer.json carried at the tag, and a tag
 * is not meant to move, so a wrong link is published for that version
 * forever. A package whose support link 404s is the same class of defect as
 * the withdrawn example that named a package existing nowhere.
 *
 * So URLs are checked twice:
 *
 *   - OFFLINE, against VERIFIED_URLS -- an allow-list carrying the date each
 *     entry was fetched. A URL that is not on the list fails the build,
 *     which forces someone to verify it rather than type it;
 *   - LIVE, under the `live` group, by fetching each one and requiring 2xx.
 *
 * The allow-list is the part that matters. A live-only check passes in a
 * repository where nobody runs the live suite.
 */

declare(strict_types=1);

namespace Eventium\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class PackageMetadataTest extends TestCase
{
    /**
     * Legal owner of the published packages. Eventium is the product name;
     * the entity is Titan Virtual Corp., as published on the contact page.
     */
    private const LEGAL_OWNER = 'Titan Virtual Corp.';

    /** The contact address published on https://www.eventium.ai/contact. */
    private const CONTACT_EMAIL = 'info@titanvx.com';

    /**
     * Every URL this package may publish, each fetched and 2xx on
     * 2026-11-11. Adding an entry means fetching it first.
     *
     * @var array<string, string>
     */
    private const VERIFIED_URLS = [
        'https://developer.eventium.ai/sdks/' => '200 on 2026-11-11',
        'https://api.eventium.ai/api/openapi.json' => '200 on 2026-11-11',
        'https://www.eventium.ai/contact' => '200 on 2026-11-11',
    ];

    /**
     * Paths published once that do not exist. Kept as a regression guard:
     * re-adding one is the specific mistake this file was written for.
     *
     * @var list<string>
     */
    private const KNOWN_BAD_URLS = [
        'https://developer.eventium.ai/support/',
        'https://developer.eventium.ai/support',
        'https://developer.eventium.ai/sdks/php/',
        'https://developer.eventium.ai/sdks/php/changelog/',
        'https://developer.eventium.ai/sdks/python/',
        'https://developer.eventium.ai/sdks/python/changelog/',
        'https://developer.eventium.ai/plans-usage/',
        'mailto:developers@eventium.ai',
        'developers@eventium.ai',
    ];

    private const ROOT = __DIR__ . '/..';

    /** @return array<string, mixed> */
    private static function composer(): array
    {
        $raw = file_get_contents(self::ROOT . '/composer.json');
        self::assertIsString($raw, 'composer.json is unreadable');
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * Every URL anywhere in composer.json, with the dotted path that
     * carries it. Walked rather than enumerated: a URL added to a field
     * nobody thought of is exactly the one that goes unverified.
     *
     * @return array<string, string>
     */
    private static function publishedUrls(): array
    {
        $found = [];
        $walk = static function (mixed $node, string $path) use (&$walk, &$found): void {
            if (is_string($node) && preg_match('#^https?://#', $node) === 1) {
                $found[$path] = $node;
                return;
            }
            if (is_array($node)) {
                foreach ($node as $key => $value) {
                    $walk($value, $path === '' ? (string) $key : $path . '.' . $key);
                }
            }
        };
        $walk(self::composer(), '');
        return $found;
    }

    public function testTheWalkFindsSomethingToCheck(): void
    {
        // Without this, every URL assertion below passes vacuously the day
        // the walker breaks. An all() over an empty set is True.
        self::assertGreaterThanOrEqual(
            2,
            count(self::publishedUrls()),
            'the URL walker found almost nothing; it is broken, not the metadata',
        );
    }

    public function testEveryPublishedUrlIsOnTheVerifiedList(): void
    {
        foreach (self::publishedUrls() as $path => $url) {
            self::assertArrayHasKey(
                $url,
                self::VERIFIED_URLS,
                sprintf(
                    '%s = %s has not been verified. Fetch it, confirm a 2xx, and add it '
                    . 'to VERIFIED_URLS with the date -- do not type a URL into package '
                    . 'metadata.',
                    $path,
                    $url,
                ),
            );
        }
    }

    public function testNoKnownDeadUrlHasCreptBack(): void
    {
        $raw = (string) file_get_contents(self::ROOT . '/composer.json');
        foreach (self::KNOWN_BAD_URLS as $bad) {
            self::assertStringNotContainsString(
                $bad,
                $raw,
                sprintf('%s does not exist and was removed once already', $bad),
            );
        }
    }

    public function testASupportDestinationIsPublished(): void
    {
        // A package with no way to report a problem is worse than one with a
        // plain contact form.
        $composer = self::composer();
        self::assertArrayHasKey('support', $composer);
        self::assertIsArray($composer['support']);
        self::assertNotEmpty(
            array_intersect(array_keys($composer['support']), ['docs', 'issues', 'email', 'source']),
            'no support destination is published',
        );
    }

    public function testTheLegalOwnerIsNamedInTheAuthors(): void
    {
        $composer = self::composer();
        self::assertArrayHasKey('authors', $composer);
        self::assertNotEmpty($composer['authors'], 'authors is empty');

        $names = array_column($composer['authors'], 'name');
        $emails = array_column($composer['authors'], 'email');
        self::assertContains(
            self::LEGAL_OWNER,
            $names,
            'authors must name the legal owner, not the product',
        );
        self::assertContains(self::CONTACT_EMAIL, $emails);
    }

    public function testTheDeclaredLicenceMatchesTheFile(): void
    {
        $composer = self::composer();
        self::assertSame('Apache-2.0', $composer['license'] ?? null);

        $licence = (string) file_get_contents(self::ROOT . '/LICENSE');
        self::assertStringContainsString('Apache License', $licence);
        self::assertStringContainsString('Version 2.0, January 2004', $licence);
        self::assertStringContainsString(
            'Copyright 2026 ' . self::LEGAL_OWNER,
            $licence,
            'the LICENSE copyright line must name the legal owner, not the product',
        );
    }

    public function testANoticeFileShipsAndNamesTheOwner(): void
    {
        // Apache-2.0 section 4(d) obliges a redistributor to propagate
        // NOTICE if one is present, so it must be IN the distribution and
        // not only in the repository.
        $notice = (string) file_get_contents(self::ROOT . '/NOTICE');
        // "Eventium SDK for PHP", matching the .NET, Go, Rust and C++
        // NOTICE files. The convention is "Eventium SDK for <language>";
        // what matters is that the first line names the product and the
        // language, not the word order.
        self::assertStringStartsWith('Eventium SDK for PHP', $notice);
        self::assertStringContainsString('Copyright 2026 ' . self::LEGAL_OWNER, $notice);
        self::assertStringContainsString('Apache License, Version 2.0', $notice);

        // The one dependency fact a recipient needs: this package has no
        // runtime dependencies, and saying so is the honest NOTICE.
        //
        // Matched case-insensitively against either wording, because the
        // property is the statement, not the adjective. Pinning the exact
        // phrase makes this fail when a sibling SDK's wording is adopted
        // and pass when the sentence is deleted.
        // \s+ between the words, not a literal space: the NOTICE is hard
        // wrapped at 76 columns, so the phrase legitimately straddles a
        // line break. A pattern that assumed one space passed only because
        // of where the wrap happened to fall.
        self::assertMatchesRegularExpression(
            '/\b(no|zero)\s+runtime\s+(package\s+)?dependencies\b/i',
            $notice,
            'the NOTICE must state that there are no runtime dependencies',
        );
    }

    public function testTheDistributionIsNotExcludingItsOwnLicence(): void
    {
        // Composer ships everything not excluded. If an archive.exclude
        // list is ever added, these four must survive it.
        $exclude = self::composer()['archive']['exclude'] ?? [];
        self::assertIsArray($exclude);
        foreach (['LICENSE', 'NOTICE', 'README.md', 'CHANGELOG.md'] as $required) {
            self::assertFileExists(self::ROOT . '/' . $required);
            self::assertNotContains('/' . $required, $exclude);
            self::assertNotContains($required, $exclude);
        }
    }

    public function testTheReadmeLinksTheChangelogRatherThanADeadUrl(): void
    {
        // There is no published changelog page, so the file in the
        // distribution is the changelog, and the README must reach it.
        $readme = (string) file_get_contents(self::ROOT . '/README.md');
        self::assertStringContainsString('CHANGELOG.md', $readme);
        foreach (self::KNOWN_BAD_URLS as $bad) {
            self::assertStringNotContainsString(
                $bad,
                $readme,
                sprintf('the README links %s, which does not exist', $bad),
            );
        }
    }

    public function testTheReadmeDirectsTheReaderToTheRegistryForAvailability(): void
    {
        // A status LITERAL flips to wrong at the moment of success, which is
        // the worst time to find it: this README asserted "Not yet" while
        // Packagist was already serving v0.1.4. A registry POINTER plus the
        // pre-release caveat is true before and after publication, so this
        // asserts those and refuses the literal's return.
        $readme = (string) file_get_contents(self::ROOT . '/README.md');
        self::assertStringContainsString('composer require eventium/sdk', $readme);
        self::assertStringContainsString('packagist.org/packages/eventium/sdk', $readme);
        self::assertStringContainsString('pre-release', $readme);
        self::assertStringNotContainsString(
            'Not yet',
            $readme,
            'the package IS on Packagist; a README claiming otherwise is the same defect inverted',
        );
    }

    public function testTheVersionMatchesTheNewestChangelogEntry(): void
    {
        // The previous form of this test asserted only that the changelog
        // CONTAINED an entry for Client::VERSION somewhere. That is satisfied
        // forever by the first entry ever written, which is why `0.1.0`
        // shipped unchanged inside the v0.1.1, v0.1.2, v0.1.3 and v0.1.4
        // releases: every consumer sent `User-Agent: eventium-php/0.1.0`
        // whatever they installed, and the guard was green the whole time.
        // A release tag is not visible from inside the package, so the
        // closest checkable proxy is the NEWEST released changelog heading --
        // which makes "I added a changelog entry and forgot the bump", and
        // "I bumped and forgot the entry", both a red suite.
        $client = (string) file_get_contents(self::ROOT . '/src/Client.php');
        self::assertSame(
            1,
            preg_match("/public const VERSION = '([^']+)'/", $client, $match),
            'Client::VERSION moved',
        );
        $version = $match[1];

        $changelog = (string) file_get_contents(self::ROOT . '/CHANGELOG.md');
        self::assertSame(
            1,
            preg_match_all('/^## \[([^\]]+)\]/m', $changelog, $headings) > 0 ? 1 : 0,
            'the changelog has no `## [version]` headings at all',
        );
        $released = array_values(array_filter(
            $headings[1],
            static fn (string $h): bool => strtolower($h) !== 'unreleased',
        ));
        self::assertNotEmpty($released, 'the changelog lists no released version');
        self::assertSame(
            $released[0],
            $version,
            sprintf(
                'Client::VERSION is %s but the newest released changelog entry is %s; '
                . 'a release that bumps one without the other ships a client that '
                . 'misreports itself in every User-Agent',
                $version,
                $released[0],
            ),
        );
    }

    // -- live -----------------------------------------------------------

    /**
     * Re-confirm the allow-list against the real web.
     *
     * A dead link in package metadata cannot be corrected after a release,
     * so this is worth running before every publish.
     */
    #[Group('live')]
    #[DataProvider('verifiedUrls')]
    public function testEveryVerifiedUrlStillAnswers(string $url): void
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 30,
                'ignore_errors' => true,
                'header' => "Accept: */*\r\nUser-Agent: eventium-sdk-metadata-check\r\n",
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        self::assertNotFalse($body, $url . ' could not be fetched at all');

        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        self::assertGreaterThanOrEqual(200, $status, $url . ' answered ' . $status);
        self::assertLessThan(
            300,
            $status,
            $url . ' answered ' . $status . '; it is published in package metadata and must exist',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function verifiedUrls(): iterable
    {
        foreach (array_keys(self::VERIFIED_URLS) as $url) {
            yield $url => [$url];
        }
    }
}

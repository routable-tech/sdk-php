<?php

declare(strict_types=1);

namespace Routable\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Tools\ReleaseCheck;

final class ReleaseCheckTest extends TestCase
{
    private const CLIENT = "final class RoutableClient\n{\n    public const VERSION = '0.2.0';\n}\n";

    private const CHANGELOG = <<<'MD'
        # Changelog

        ## [Unreleased]

        ## [0.2.0] - 2026-12-05

        ### Added

        - Something new.

        ## [0.1.3] - 2026-11-05

        ### Fixed

        - Something old.
        MD;

    private const TAGS = ['v0.1.0', 'v0.1.3', 'v0.1.2'];

    /**
     * @return iterable<string, array{string, string, string, list<string>, list<string>}>
     */
    public static function cases(): iterable
    {
        yield 'ready' => ['0.2.0', self::CLIENT, self::CHANGELOG, self::TAGS, []];
        yield 'the first release' => ['0.2.0', self::CLIENT, self::CHANGELOG, [], []];
        yield 'other tags are ignored' => ['0.2.0', self::CLIENT, self::CHANGELOG, ['v9', 'latest', 'v1.0', 'v0.1.3'], []];

        yield 'a v in front' => ['v0.2.0', self::CLIENT, self::CHANGELOG, self::TAGS, ["v0.2.0 isn't a version: use X.Y.Z, like 1.4.0, without a v"]];
        yield 'two parts' => ['0.2', self::CLIENT, self::CHANGELOG, self::TAGS, ["0.2 isn't a version: use X.Y.Z, like 1.4.0, without a v"]];
        yield 'a pre-release' => ['0.2.0-rc1', self::CLIENT, self::CHANGELOG, self::TAGS, ["0.2.0-rc1 isn't a version: use X.Y.Z, like 1.4.0, without a v"]];
        yield 'a leading zero' => ['0.02.0', self::CLIENT, self::CHANGELOG, self::TAGS, ["0.02.0 isn't a version: use X.Y.Z, like 1.4.0, without a v"]];
        yield 'empty' => ['', self::CLIENT, self::CHANGELOG, self::TAGS, [" isn't a version: use X.Y.Z, like 1.4.0, without a v"]];

        yield 'already released' => ['0.2.0', self::CLIENT, self::CHANGELOG, [...self::TAGS, 'v0.2.0'], ['v0.2.0 is already released']];
        yield 'below the latest' => ['0.2.0', self::CLIENT, self::CHANGELOG, [...self::TAGS, 'v0.10.0'], ["0.2.0 isn't above the latest release, 0.10.0"]];

        yield 'VERSION not bumped' => [
            '0.2.0',
            str_replace("'0.2.0'", "'0.1.3'", self::CLIENT),
            self::CHANGELOG,
            self::TAGS,
            ['RoutableClient::VERSION is 0.1.3, not 0.2.0'],
        ];
        yield 'no VERSION' => ['0.2.0', "final class RoutableClient {}\n", self::CHANGELOG, self::TAGS, ['RoutableClient has no VERSION constant']];

        yield 'still under Unreleased' => [
            '0.2.0',
            self::CLIENT,
            str_replace('## [0.2.0] - 2026-12-05', '', self::CHANGELOG),
            self::TAGS,
            ["CHANGELOG.md has no \"## [0.2.0] - YYYY-MM-DD\" section: move what's under Unreleased into one"],
        ];
        yield 'a section with no date' => [
            '0.2.0',
            self::CLIENT,
            str_replace('## [0.2.0] - 2026-12-05', '## [0.2.0]', self::CHANGELOG),
            self::TAGS,
            ["CHANGELOG.md's 0.2.0 section has no valid date (YYYY-MM-DD)"],
        ];
        yield 'an impossible date' => [
            '0.2.0',
            self::CLIENT,
            str_replace('2026-12-05', '2026-02-30', self::CHANGELOG),
            self::TAGS,
            ["CHANGELOG.md's 0.2.0 section has no valid date (YYYY-MM-DD)"],
        ];
        yield 'an empty section' => [
            '0.2.0',
            self::CLIENT,
            "## [Unreleased]\n\n## [0.2.0] - 2026-12-05\n\n## [0.1.3] - 2026-11-05\n\n- Old.\n",
            self::TAGS,
            ["CHANGELOG.md's 0.2.0 section is empty"],
        ];
        yield 'a heading for 0.2.0 doesn\'t count for 0.2.0.1-like prefixes' => [
            '0.2.1',
            str_replace("'0.2.0'", "'0.2.1'", self::CLIENT),
            self::CHANGELOG,
            self::TAGS,
            ["CHANGELOG.md has no \"## [0.2.1] - YYYY-MM-DD\" section: move what's under Unreleased into one"],
        ];

        yield 'everything wrong at once' => [
            '0.1.3',
            str_replace("'0.2.0'", "'0.1.2'", self::CLIENT),
            "## [Unreleased]\n",
            self::TAGS,
            [
                'v0.1.3 is already released',
                'RoutableClient::VERSION is 0.1.2, not 0.1.3',
                "CHANGELOG.md has no \"## [0.1.3] - YYYY-MM-DD\" section: move what's under Unreleased into one",
            ],
        ];
    }

    /**
     * @param list<string> $tags
     * @param list<string> $want
     */
    #[DataProvider('cases')]
    public function testProblems(string $version, string $client, string $changelog, array $tags, array $want): void
    {
        self::assertSame($want, ReleaseCheck::problems($version, $client, $changelog, $tags));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notesCases(): iterable
    {
        yield 'a middle section, up to the next' => ['0.2.0', "### Added\n\n- Something new."];
        yield 'the last section, to the end' => ['0.1.3', "### Fixed\n\n- Something old."];
        yield 'no such section' => ['9.9.9', ''];
    }

    #[DataProvider('notesCases')]
    public function testNotes(string $version, string $want): void
    {
        self::assertSame($want, ReleaseCheck::notes(self::CHANGELOG, $version));
    }

    public function testNotesWithWindowsLineEnds(): void
    {
        self::assertSame("- A.\n- B.", ReleaseCheck::notes("## [1.0.0] - 2026-01-01\r\n- A.\r\n- B.\r\n## [0.9.0] - 2025-12-01\r\n", '1.0.0'));
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function latestCases(): iterable
    {
        yield 'none' => [[], null];
        yield 'only other tags' => [['latest', 'v1', 'release-2'], null];
        yield 'compared as versions, not text' => [['v0.9.0', 'v0.10.0', 'v0.2.0'], '0.10.0'];
        yield 'one' => [['v1.0.0'], '1.0.0'];
    }

    /**
     * @param list<string> $tags
     */
    #[DataProvider('latestCases')]
    public function testLatest(array $tags, ?string $want): void
    {
        self::assertSame($want, ReleaseCheck::latest($tags));
    }
}

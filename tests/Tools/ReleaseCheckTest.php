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

    /**
     * Runs the command in-process against this checkout, with its tags in a file as the release workflow writes them.
     *
     * @param list<string>|null                       $tags the tags file's lines; null: no tags file at that path
     * @param callable(string, string): list<string> $args the command's arguments, given the notes and tags files
     *
     * @return array{int, string, string, string} the exit status, what it printed, its errors, the notes it wrote
     */
    private static function command(?array $tags, callable $args): array
    {
        $dir = sys_get_temp_dir() . '/release-check-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $notes = $dir . '/notes.md';
        $tagsFile = $dir . '/tags.txt';
        if ($tags !== null) {
            file_put_contents($tagsFile, implode("\n", $tags) . "\n");
        }
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);

        try {
            $status = ReleaseCheck::run($args($notes, $tagsFile), \dirname(__DIR__, 2), $out, $err);
            rewind($out);
            rewind($err);

            return [$status, (string) stream_get_contents($out), (string) stream_get_contents($err), is_file($notes) ? (string) file_get_contents($notes) : ''];
        } finally {
            fclose($out);
            fclose($err);
            foreach ([$notes, $tagsFile] as $made) {
                if (is_file($made)) {
                    unlink($made);
                }
            }
            rmdir($dir);
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function unreleasedTags(): iterable
    {
        yield 'no tags' => [[]];
        yield 'an older release' => [['v0.0.1']];
        yield "tags that aren't releases" => [['nightly', '', '  ']];
    }

    /**
     * This checkout's own version, against tags that haven't released it.
     *
     * @param list<string> $tags
     */
    #[DataProvider('unreleasedTags')]
    public function testTheCommandWritesTheNotes(array $tags): void
    {
        $version = \Routable\RoutableClient::VERSION;

        [$status, $out, $err, $notes] = self::command($tags, static fn(string $notes, string $file): array => [$version, $notes, $file]);

        self::assertSame(0, $status, $err);
        self::assertSame("{$version} can be released\n", $out);
        self::assertSame(ReleaseCheck::notes((string) file_get_contents(\dirname(__DIR__, 2) . '/CHANGELOG.md'), $version) . "\n", $notes);
    }

    public function testTheCommandReadsTheTagsFile(): void
    {
        $version = \Routable\RoutableClient::VERSION;

        [$status, , $err, $notes] = self::command(['v0.0.1', " v{$version} "], static fn(string $notes, string $file): array => [$version, $notes, $file]);

        self::assertSame(1, $status);
        self::assertStringContainsString("::error::v{$version} is already released\n", $err);
        self::assertSame('', $notes, "no notes for a version that can't be released");
    }

    /**
     * @return iterable<string, array{list<string>|null, callable(string, string): list<string>, int, string}>
     */
    public static function refusedCases(): iterable
    {
        $usage = "usage: php tools/release-check.php <X.Y.Z> <notes file> <tags file>\n";

        yield 'no arguments' => [[], static fn(): array => [], 2, $usage];
        yield 'only the version' => [[], static fn(): array => ['0.2.0'], 2, $usage];
        yield 'no tags file' => [[], static fn(string $notes): array => ['0.2.0', $notes], 2, $usage];
        yield 'an empty argument' => [[], static fn(string $notes, string $file): array => ['', $notes, $file], 2, $usage];
        yield 'too many arguments' => [[], static fn(string $notes, string $file): array => ['0.2.0', $notes, $file, 'more'], 2, $usage];
        yield 'a missing tags file' => [null, static fn(string $notes, string $file): array => ['0.2.0', $notes, $file], 2, "can't read the tags file"];
        yield 'not a version' => [[], static fn(string $notes, string $file): array => ['v1', $notes, $file], 1, "::error::v1 isn't a version"];
    }

    /**
     * @param list<string>|null                       $tags
     * @param callable(string, string): list<string> $args
     */
    #[DataProvider('refusedCases')]
    public function testTheCommandRefuses(?array $tags, callable $args, int $status, string $says): void
    {
        [$got, $out, $err, $notes] = self::command($tags, $args);

        self::assertSame($status, $got);
        self::assertStringContainsString($says, $err);
        self::assertSame('', $out);
        self::assertSame('', $notes);
    }
}

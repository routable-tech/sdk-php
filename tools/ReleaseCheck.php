<?php

declare(strict_types=1);

namespace Routable\Tools;

/**
 * What a release must be before the release workflow tags it: a new X.Y.Z, above every released version, equal to
 * RoutableClient::VERSION (the User-Agent's), with a dated CHANGELOG section of its own. Its notes are that section.
 */
final class ReleaseCheck
{
    private const VERSION = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/';

    /**
     * Every reason the version can't be released; empty when it can.
     *
     * @param list<string> $tags the repo's tags
     *
     * @return list<string>
     */
    public static function problems(string $version, string $clientSource, string $changelog, array $tags): array
    {
        if (preg_match(self::VERSION, $version) !== 1) {
            return ["{$version} isn't a version: use X.Y.Z, like 1.4.0, without a v"];
        }
        $problems = [];

        if (\in_array("v{$version}", $tags, true)) {
            $problems[] = "v{$version} is already released";
        } elseif (($latest = self::latest($tags)) !== null && version_compare($version, $latest, '<=')) {
            $problems[] = "{$version} isn't above the latest release, {$latest}";
        }

        if (preg_match("/public const VERSION = '([^']*)';/", $clientSource, $m) !== 1) {
            $problems[] = 'RoutableClient has no VERSION constant';
        } elseif ($m[1] !== $version) {
            $problems[] = "RoutableClient::VERSION is {$m[1]}, not {$version}";
        }

        $heading = self::heading($changelog, $version);
        if ($heading === null) {
            $problems[] = "CHANGELOG.md has no \"## [{$version}] - YYYY-MM-DD\" section: move what's under Unreleased into one";
        } elseif (!self::isDate($heading)) {
            $problems[] = "CHANGELOG.md's {$version} section has no valid date (YYYY-MM-DD)";
        } elseif (self::notes($changelog, $version) === '') {
            $problems[] = "CHANGELOG.md's {$version} section is empty";
        }

        return $problems;
    }

    /** The version's CHANGELOG section, without its heading: the GitHub release's notes. */
    public static function notes(string $changelog, string $version): string
    {
        $lines = preg_split('/\R/', $changelog) ?: [];
        $in = false;
        $notes = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '## ')) {
                if ($in) {
                    break;
                }
                $in = str_starts_with($line, '## [' . $version . ']');
                continue;
            }
            if ($in) {
                $notes[] = $line;
            }
        }

        return trim(implode("\n", $notes));
    }

    /**
     * The highest released version among tags like v1.2.3; null when there's none.
     *
     * @param list<string> $tags
     */
    public static function latest(array $tags): ?string
    {
        $versions = [];
        foreach ($tags as $tag) {
            if (str_starts_with($tag, 'v') && preg_match(self::VERSION, substr($tag, 1)) === 1) {
                $versions[] = substr($tag, 1);
            }
        }
        usort($versions, static fn(string $a, string $b): int => version_compare($a, $b));

        return $versions === [] ? null : $versions[\count($versions) - 1];
    }

    /** The rest of the version's heading line (` - 2026-12-05`), or null when there's no heading for it. */
    private static function heading(string $changelog, string $version): ?string
    {
        if (preg_match('/^## \[' . preg_quote($version, '/') . '\](.*)$/m', $changelog, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    private static function isDate(string $rest): bool
    {
        if (preg_match('/^ - (\d{4})-(\d{2})-(\d{2})\s*$/', $rest, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}

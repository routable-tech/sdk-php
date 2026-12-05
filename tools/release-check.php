<?php

declare(strict_types=1);

// The release workflow's gate: php tools/release-check.php <X.Y.Z> <notes file>. Lists every problem and exits 1, or
// writes the version's CHANGELOG section to the notes file for the GitHub release. Reads the repo's tags with git.

require __DIR__ . '/../vendor/autoload.php';

use Routable\Tools\ReleaseCheck;

$args = \is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$version = \is_string($args[1] ?? null) ? $args[1] : '';
$notesFile = \is_string($args[2] ?? null) ? $args[2] : '';
if ($version === '' || $notesFile === '') {
    fwrite(\STDERR, "usage: php tools/release-check.php <X.Y.Z> <notes file>\n");
    exit(2);
}

$root = dirname(__DIR__);
exec('git -C ' . escapeshellarg($root) . ' tag --list', $tags, $status);
if ($status !== 0) {
    fwrite(\STDERR, "couldn't list the repo's tags\n");
    exit(2);
}
$changelog = (string) file_get_contents($root . '/CHANGELOG.md');
$client = (string) file_get_contents($root . '/src/RoutableClient.php');

$problems = ReleaseCheck::problems($version, $client, $changelog, array_values($tags));
foreach ($problems as $problem) {
    fwrite(\STDERR, "::error::{$problem}\n");
}
if ($problems !== []) {
    exit(1);
}
file_put_contents($notesFile, ReleaseCheck::notes($changelog, $version) . "\n");
echo "{$version} can be released\n";

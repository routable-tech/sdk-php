<?php

declare(strict_types=1);

// The release workflow's gate: php tools/release-check.php <X.Y.Z> <notes file> <tags file>. See ReleaseCheck::run().

require __DIR__ . '/../vendor/autoload.php';

exit(Routable\Tools\ReleaseCheck::run(array_slice((array) ($_SERVER['argv'] ?? []), 1), dirname(__DIR__), \STDOUT, \STDERR));

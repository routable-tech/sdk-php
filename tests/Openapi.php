<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

/**
 * The public openapi the SDK is checked against: ROUTABLE_OPENAPI when set (CI downloads the one published on the docs
 * site), or the backend's beside the SDK in the workspace. Read once, as YAML, so the source's layout and the
 * published bundle's read the same.
 */
final class Openapi
{
    /** @var array<mixed>|null */
    private static ?array $spec = null;

    public static function path(): ?string
    {
        $fromEnv = getenv('ROUTABLE_OPENAPI');
        if (\is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }
        $beside = __DIR__ . '/../../../_backend/api/public/openapi.yaml';

        return is_file($beside) ? $beside : null;
    }

    /**
     * The spec, or the test skipped when there's none to read. A ROUTABLE_OPENAPI that names no readable file fails.
     *
     * @return array<mixed>
     */
    public static function spec(): array
    {
        if (self::$spec !== null) {
            return self::$spec;
        }
        $path = self::path();
        if ($path === null) {
            Assert::markTestSkipped('No openapi: set ROUTABLE_OPENAPI, or check the SDK out beside the backend.');
        }
        Assert::assertFileIsReadable($path, 'ROUTABLE_OPENAPI names no readable file');

        return self::$spec = self::parse((string) file_get_contents($path));
    }

    /**
     * @return array<mixed>
     */
    public static function parse(string $yaml): array
    {
        $spec = Yaml::parse($yaml);
        Assert::assertIsArray($spec);

        return $spec;
    }
}

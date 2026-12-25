<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SDK serves every brand, so nothing in it names a website, an API address or a repo of ours. Each developer passes
 * their own API's address (`base_url`).
 */
final class NoAddressesTest extends TestCase
{
    private const OURS = '#routable\.(?:tech|sh)\b|routable-' . 'tech|github\.com/routable#i';

    /**
     * @return iterable<string, array{string}>
     */
    public static function files(): iterable
    {
        $root = \dirname(__DIR__);
        foreach (['README.md', 'CHANGELOG.md', 'composer.json'] as $file) {
            yield $file => [$root . '/' . $file];
        }
        foreach (['src', 'tests', 'tools', '.github'] as $folder) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                yield substr($file->getPathname(), \strlen($root) + 1) => [$file->getPathname()];
            }
        }
    }

    #[DataProvider('files')]
    public function testNoFileNamesAnAddressOfOurs(string $file): void
    {
        self::assertDoesNotMatchRegularExpression(self::OURS, (string) file_get_contents($file));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function texts(): iterable
    {
        yield 'the website' => ['https://routable.' . 'tech', 1];
        yield 'the docs' => ['docs.routable.' . 'tech/api', 1];
        yield 'the sandbox' => ['https://api.routable.' . 'sh/v1', 1];
        yield 'the organization' => ['routable-' . 'tech/sdk-php', 1];
        yield 'the package' => ['composer require routable/routable-php', 0];
        yield 'a sentence' => ['Sent to Routable. Then it answers.', 0];
        yield 'an example' => ['https://api.example.com/v1', 0];
    }

    #[DataProvider('texts')]
    public function testThePattern(string $text, int $matches): void
    {
        self::assertSame($matches, preg_match(self::OURS, $text));
    }
}

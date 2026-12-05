<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Routable\Http\Response;
use Routable\Resource\File;

final class FileTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR";

    public function testFromResponse(): void
    {
        $file = File::fromResponse(new Response(200, ['Content-Type' => 'image/png'], self::PNG));

        self::assertSame('image/png', $file->contentType);
        self::assertSame(self::PNG, $file->content);
        self::assertSame(\strlen(self::PNG), $file->size());
    }

    public function testMediaTypeParametersAreKept(): void
    {
        $file = File::fromResponse(new Response(200, ['content-type' => 'image/svg+xml; charset=utf-8'], '<svg/>'));

        self::assertSame('image/svg+xml; charset=utf-8', $file->contentType);
    }

    public function testNoContentTypeIsOctetStream(): void
    {
        $file = File::fromResponse(new Response(200, [], self::PNG));

        self::assertSame('application/octet-stream', $file->contentType);
    }

    public function testDebugOutputShowsTheSizeNotTheBytes(): void
    {
        $file = new File('image/png', self::PNG);

        self::assertSame(['contentType' => 'image/png', 'size' => \strlen(self::PNG)], $file->__debugInfo());
        self::assertStringNotContainsString('IHDR', print_r($file, true));
    }
}

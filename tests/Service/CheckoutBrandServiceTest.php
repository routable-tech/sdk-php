<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\LogoVariant;
use Routable\Exception\ApiErrorException;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Exception\TransportException;
use Routable\Http\Response;
use Routable\Internal\Requester;
use Routable\Resource\CheckoutBrand;
use Routable\RoutableClient;
use Routable\Service\CheckoutBrandService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class CheckoutBrandServiceTest extends ApiTestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01";

    private CheckoutBrandService $brands;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->brands = new CheckoutBrandService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('checkout_brand'), Fixture::json('checkout_brand_minimal')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->brands->list(['limit' => 2]);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/checkout-brands?limit=2', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertTrue($page->hasMore);
        self::assertSame(['cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', 'cb_Min1mal00000000000000000'], array_map(static fn(CheckoutBrand $b) => $b->id, $page->data));

        $ids = array_map(static fn(CheckoutBrand $b) => $b->id, iterator_to_array($page->autoPaging(), false));
        self::assertSame(['cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', 'cb_Min1mal00000000000000000'], $ids);
        self::assertSame('/checkout-brands?starting_after=cb_Min1mal00000000000000000&limit=2', self::pathOf($this->http->lastRequest()->url));
    }

    public function testListWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->brands->list();

        self::assertSame('/checkout-brands', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->isEmpty());
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('checkout_brand'), ['ETag' => '"5"']);

        $brand = $this->brands->retrieve('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/checkout-brands/cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', self::pathOf($request->url));
        self::assertSame('Main shop', $brand->name);
    }

    public function testRetrieveDeletedOrUnknown(): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        $this->expectException(NotFoundException::class);
        $this->brands->retrieve('cb_deleted000000000000000');
    }

    public function testEmptyIdIsRefusedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->brands->retrieve('');
        } finally {
            self::assertSame([], $this->http->requests);
        }
    }

    // ── Logos ────────────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{LogoVariant|string, string}>
     */
    public static function variants(): iterable
    {
        yield 'light enum' => [LogoVariant::Light, 'light'];
        yield 'dark enum' => [LogoVariant::Dark, 'dark'];
        yield 'light string' => ['light', 'light'];
        yield 'dark string' => ['dark', 'dark'];
    }

    #[DataProvider('variants')]
    public function testRetrieveLogo(LogoVariant|string $variant, string $segment): void
    {
        $this->http->queue(new Response(200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=300'], self::PNG));

        /** @phpstan-ignore argument.type (strings from a provider) */
        $logo = $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', $variant);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/checkout-brands/cb_4Hq8mN2pQ7rS1tUv3wY6zB8c/logo/' . $segment, self::pathOf($request->url));
        self::assertSame('Bearer ' . self::API_KEY, $request->header('Authorization'));
        self::assertSame('image/png, application/json', $request->header('Accept'), 'errors still come as JSON');
        self::assertSame(Requester::userAgent(), $request->header('User-Agent'));
        self::assertNull($request->header('Idempotency-Key'));
        self::assertNull($request->body);
        self::assertSame('image/png', $logo->contentType);
        self::assertSame(self::PNG, $logo->content, 'the bytes untouched');
    }

    public function testRetrieveLogoDefaultsToLight(): void
    {
        $this->http->queue(new Response(200, ['Content-Type' => 'image/png'], self::PNG));

        $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');

        self::assertSame('/checkout-brands/cb_4Hq8mN2pQ7rS1tUv3wY6zB8c/logo/light', self::pathOf($this->http->lastRequest()->url));
    }

    public function testRetrieveLogoFromTheBrandsLogoUrlIsTheSameRequest(): void
    {
        // `logo.light` carries a cache-busting `?v=`; retrieveLogo() fetches the same image without it.
        $brand = CheckoutBrand::fromArray(Fixture::json('checkout_brand'));
        self::assertStringStartsWith('/v1/checkout-brands/' . $brand->id . '/logo/light', (string) $brand->logo->light);
        $this->http->queue(new Response(200, ['Content-Type' => 'image/png'], self::PNG));

        $this->brands->retrieveLogo($brand->id, LogoVariant::Light);

        self::assertSame('/checkout-brands/' . $brand->id . '/logo/light', self::pathOf($this->http->lastRequest()->url));
    }

    public function testRetrieveLogoNone(): void
    {
        $this->http->queueError(404, 'invalid_request_error', 'resource_missing');

        $this->expectException(NotFoundException::class);
        $this->brands->retrieveLogo('cb_Min1mal00000000000000000', LogoVariant::Dark);
    }

    public function testRetrieveLogoBadVariantFromTheApi(): void
    {
        $this->http->queueError(400, 'invalid_request_error', 'invalid_request', 'variant');

        try {
            /** @phpstan-ignore argument.type (a variant the API refuses) */
            $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', 'sepia');
            self::fail('Expected an InvalidRequestException.');
        } catch (InvalidRequestException $e) {
            self::assertSame('variant', $e->param);
        }
        self::assertSame('/checkout-brands/cb_4Hq8mN2pQ7rS1tUv3wY6zB8c/logo/sepia', self::pathOf($this->http->lastRequest()->url));
    }

    public function testRetrieveLogoUnknownVariantIsRefusedBeforeSending(): void
    {
        try {
            $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', LogoVariant::Unknown);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('light or dark', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badLogoArguments(): iterable
    {
        yield 'empty id' => ['', 'light'];
        yield 'empty variant' => ['cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', ' '];
    }

    #[DataProvider('badLogoArguments')]
    public function testRetrieveLogoEmptyArgumentsAreRefusedBeforeSending(string $id, string $variant): void
    {
        try {
            /** @phpstan-ignore argument.type (bad arguments on purpose) */
            $this->brands->retrieveLogo($id, $variant);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException) {
        }
        self::assertSame([], $this->http->requests);
    }

    public function testRetrieveLogoEscapesTheSegments(): void
    {
        $this->http->queue(new Response(200, ['Content-Type' => 'image/png'], self::PNG));

        /** @phpstan-ignore argument.type (a variant the API refuses) */
        $this->brands->retrieveLogo('cb_a/b', 'li?ght');

        self::assertSame('/checkout-brands/cb_a%2Fb/logo/li%3Fght', self::pathOf($this->http->lastRequest()->url));
    }

    public function testRetrieveLogoIsRetriedLikeAnyGet(): void
    {
        $this->http->queueTransportError();
        $this->http->queueError(503, 'api_error', 'unavailable');
        $this->http->queue(new Response(200, ['Content-Type' => 'image/png'], self::PNG));

        $logo = $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');

        self::assertSame(self::PNG, $logo->content);
        self::assertCount(3, $this->http->requests);
        self::assertCount(2, $this->sleeper->sleeps);
    }

    public function testRetrieveLogoGivesUpAfterMaxRetries(): void
    {
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueError(502, 'api_error', 'bad_gateway');
        $this->http->queue(new Response(503, ['Content-Type' => 'text/html'], '<html>down</html>'));

        try {
            $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');
            self::fail('Expected an ApiErrorException.');
        } catch (ApiErrorException $e) {
            self::assertSame(503, $e->httpStatus);
        }
        self::assertCount(3, $this->http->requests);
    }

    public function testRetrieveLogoTransportErrorAfterRetries(): void
    {
        $this->http->queueTransportError('timeout 0');
        $this->http->queueTransportError('timeout 1');
        $this->http->queueTransportError('timeout 2');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('timeout 2');
        $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');
    }

    public function testRetrieveLogoKeepsAnyContentTypeTheApiSends(): void
    {
        // The body is never parsed: a JSON-looking 200 is still handed back as bytes.
        $this->http->queueJson(200, ['not' => 'an image']);

        $file = $this->brands->retrieveLogo('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');

        self::assertSame('application/json', $file->contentType);
        self::assertSame('{"not":"an image"}', $file->content);
    }

    public function testJsonRequestsStillAcceptJsonOnly(): void
    {
        $this->http->queueJson(200, Fixture::json('checkout_brand'));

        $this->brands->retrieve('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c');

        self::assertSame('application/json', $this->http->lastRequest()->header('Accept'));
    }
}

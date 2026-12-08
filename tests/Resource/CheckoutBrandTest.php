<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\LogoVariant;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\CheckoutBrand;
use Routable\Tests\Support\Fixture;

final class CheckoutBrandTest extends TestCase
{
    public function testFullBrand(): void
    {
        $data = Fixture::json('checkout_brand');
        $brand = CheckoutBrand::fromArray($data);

        self::assertSame('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', $brand->id);
        self::assertSame('Main shop', $brand->name);
        self::assertSame('Example Shop', $brand->displayName);
        self::assertSame('#1a73e8', $brand->buttonColor);
        self::assertSame('/v1/checkout-brands/cb_4Hq8mN2pQ7rS1tUv3wY6zB8c/logo/light?v=3', $brand->logo->light);
        self::assertSame('/v1/checkout-brands/cb_4Hq8mN2pQ7rS1tUv3wY6zB8c/logo/dark?v=1', $brand->logo->dark);
        self::assertTrue($brand->logo->has(LogoVariant::Light));
        self::assertTrue($brand->logo->has(LogoVariant::Dark));
        self::assertSame($data['logo'], $brand->logo->raw);
        self::assertTrue($brand->showSavedCards);
        self::assertTrue($brand->isDefault);
        self::assertSame(5, $brand->version);
        self::assertSame('2026-10-01T08:00:00+00:00', $brand->createdAt->format(\DATE_ATOM));
        self::assertSame('2026-10-11T09:30:00.123456+00:00', $brand->updatedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertFalse($brand->livemode);
        self::assertSame($data, $brand->raw);
    }

    public function testMinimalBrandHasNullsForWhatIsNotSet(): void
    {
        $brand = CheckoutBrand::fromArray(Fixture::json('checkout_brand_minimal'));

        self::assertNull($brand->buttonColor, 'the page default');
        self::assertNull($brand->logo->light);
        self::assertNull($brand->logo->dark);
        self::assertFalse($brand->logo->has(LogoVariant::Light));
        self::assertFalse($brand->logo->has(LogoVariant::Dark));
        self::assertFalse($brand->showSavedCards);
        self::assertFalse($brand->isDefault);
        self::assertTrue($brand->livemode);
    }

    /**
     * A brand is the payment page's look only: it never routes payments, so it has no routing profile. An answer from
     * before brands stopped routing still reads, its profile left in raw.
     */
    public function testABrandHasNoRoutingProfile(): void
    {
        self::assertFalse(property_exists(CheckoutBrand::class, 'routingProfile'));

        $old = Fixture::with('checkout_brand', ['routing_profile' => 'rp_9xK2mN4pQ7rS1tUv3wY6zB8c']);
        $brand = CheckoutBrand::fromArray($old);

        self::assertSame('rp_9xK2mN4pQ7rS1tUv3wY6zB8c', $brand->raw['routing_profile']);
    }

    public function testLightOnly(): void
    {
        $brand = CheckoutBrand::fromArray(Fixture::set(Fixture::json('checkout_brand'), 'logo.dark', null));

        self::assertTrue($brand->logo->has(LogoVariant::Light));
        self::assertFalse($brand->logo->has(LogoVariant::Dark));
        self::assertFalse($brand->logo->has(LogoVariant::Unknown));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidBrands(): iterable
    {
        $required = ['id', 'name', 'display_name', 'logo', 'show_saved_cards', 'is_default', 'version', 'created_at', 'updated_at', 'livemode'];
        foreach ($required as $field) {
            yield 'missing ' . $field => [Fixture::with('checkout_brand', [], [$field]), $field, 'is missing'];
        }
        yield 'int button_color' => [Fixture::with('checkout_brand', ['button_color' => 0x1A73E8]), 'button_color', 'must be a string, got int'];
        yield 'logo a string' => [Fixture::with('checkout_brand', ['logo' => '/logo.png']), 'logo', 'must be an object, got string'];
        yield 'logo light not a string' => [Fixture::set(Fixture::json('checkout_brand'), 'logo.light', true), 'logo.light', 'must be a string, got bool'];
        yield 'bad created_at' => [Fixture::with('checkout_brand', ['created_at' => 'yesterday']), 'created_at', 'must be an RFC 3339 date-time, got "yesterday"'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidBrands')]
    public function testInvalidBrandNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            CheckoutBrand::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

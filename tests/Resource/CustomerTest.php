<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\Customer;
use Routable\Tests\Support\Fixture;

final class CustomerTest extends TestCase
{
    public function testFullCustomer(): void
    {
        $data = Fixture::json('customer_full');
        $c = Customer::fromArray($data);

        self::assertSame('cus_7Lp3xR8kN2vQ5wTy', $c->id);
        self::assertSame('ada@example.com', $c->email);
        self::assertSame('Ada Lovelace', $c->name);
        self::assertSame('+447700900123', $c->phone);
        self::assertSame('2026-10-01T12:00:00+00:00', $c->createdAt->format(\DATE_ATOM));
        self::assertSame('2026-10-11T09:30:00.123456+00:00', $c->updatedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertNull($c->deletedAt);
        self::assertFalse($c->isDeleted());
        self::assertFalse($c->livemode);
        self::assertSame(['tier' => 'gold', 'crm_id' => 'A-1001'], $c->metadata);
        self::assertSame($data, $c->raw);
    }

    public function testCustomerHasNoMerchantReference(): void
    {
        self::assertFalse(property_exists(Customer::class, 'externalRef'), 'a customer is identified by its cus_ ID only');

        $c = Customer::fromArray(Fixture::with('customer_full', ['external_ref' => 'user-42']));
        self::assertSame(['tier' => 'gold', 'crm_id' => 'A-1001'], $c->metadata, 'an unknown field is ignored');
    }

    public function testDeletedCustomerWithoutDetails(): void
    {
        $c = Customer::fromArray(Fixture::json('customer_deleted'));

        self::assertSame('cus_De1etedCustomer01', $c->id);
        self::assertTrue($c->isDeleted());
        self::assertSame('2026-10-10T16:45:00+00:00', $c->deletedAt?->format(\DATE_ATOM));
        self::assertTrue($c->livemode);
        foreach (['email', 'name', 'phone'] as $property) {
            self::assertNull($c->{$property}, $property);
        }
        self::assertSame([], $c->metadata, 'metadata is optional and defaults to empty');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidCustomers(): iterable
    {
        foreach (['id', 'created_at', 'updated_at', 'livemode'] as $required) {
            yield 'missing ' . $required => [Fixture::with('customer_full', [], [$required]), $required, 'is missing'];
        }

        yield 'int email' => [Fixture::with('customer_full', ['email' => 1]), 'email', 'must be a string, got int'];
        yield 'bool phone' => [Fixture::with('customer_full', ['phone' => true]), 'phone', 'must be a string, got bool'];
        yield 'bad deleted_at' => [Fixture::with('customer_full', ['deleted_at' => 'today']), 'deleted_at', 'must be an RFC 3339 date-time, got "today"'];
        yield 'string livemode' => [Fixture::with('customer_full', ['livemode' => 'true']), 'livemode', 'must be a boolean, got string'];
        yield 'metadata a list' => [Fixture::with('customer_full', ['metadata' => ['a']]), 'metadata', 'must be an object, got list'];
        yield 'metadata value not a string' => [Fixture::with('customer_full', ['metadata' => ['n' => 1]]), 'metadata.n', 'must be a string, got int'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidCustomers')]
    public function testInvalidCustomerNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            Customer::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

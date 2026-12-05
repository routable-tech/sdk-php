<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\Mode;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\Account;
use Routable\Tests\Support\Fixture;

final class AccountTest extends TestCase
{
    public function testAccount(): void
    {
        $data = Fixture::json('account');
        $account = Account::fromArray($data);

        self::assertSame('account', Account::OBJECT);
        self::assertSame('acct_4Gh7kL2mN9pQ3rTx', $account->id);
        self::assertSame('Acme', $account->name);
        self::assertSame(Mode::Pro, $account->mode);
        self::assertFalse($account->livemode);
        self::assertSame($data, $account->raw);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, Mode, bool}>
     */
    public static function modes(): iterable
    {
        yield 'lite in production' => [Fixture::with('account', ['mode' => 'lite', 'livemode' => true]), Mode::Lite, true];
        yield 'pro in the sandbox' => [Fixture::json('account'), Mode::Pro, false];
        yield 'a mode from the future' => [Fixture::with('account', ['mode' => 'turbo']), Mode::Unknown, false];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('modes')]
    public function testModes(array $data, Mode $mode, bool $livemode): void
    {
        $account = Account::fromArray($data);

        self::assertSame($mode, $account->mode);
        self::assertSame($livemode, $account->livemode);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidAccounts(): iterable
    {
        yield 'no id' => [Fixture::with('account', [], ['id']), 'id', 'is missing'];
        yield 'no name' => [Fixture::with('account', [], ['name']), 'name', 'is missing'];
        yield 'int name' => [Fixture::with('account', ['name' => 7]), 'name', 'must be a string, got int'];
        yield 'no mode' => [Fixture::with('account', [], ['mode']), 'mode', 'is missing'];
        yield 'string livemode' => [Fixture::with('account', ['livemode' => 'false']), 'livemode', 'must be a boolean, got string'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidAccounts')]
    public function testInvalidAccountNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            Account::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

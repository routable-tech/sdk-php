<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\Mode;
use Routable\Exception\ApiErrorException;
use Routable\Exception\AuthenticationException;
use Routable\Exception\PermissionException;
use Routable\Internal\Requester;
use Routable\RoutableClient;
use Routable\Service\AccountService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class AccountServiceTest extends ApiTestCase
{
    private AccountService $account;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->account = new AccountService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::with('account', ['mode' => 'lite']));

        $account = $this->account->retrieve();

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/account', self::pathOf($request->url));
        self::assertSame('Bearer ' . self::API_KEY, $request->header('Authorization'));
        self::assertNull($request->body);
        self::assertNull($request->header('Idempotency-Key'));
        self::assertSame('acct_4Gh7kL2mN9pQ3rTx', $account->id);
        self::assertSame('Acme', $account->name);
        self::assertSame(Mode::Lite, $account->mode);
        self::assertFalse($account->livemode);
    }

    /**
     * @return iterable<string, array{int, string, string, class-string<\Throwable>}>
     */
    public static function refusals(): iterable
    {
        yield '401 key not valid' => [401, 'authentication_error', 'api_key_invalid', AuthenticationException::class];
        yield '401 key revoked' => [401, 'authentication_error', 'api_key_revoked', AuthenticationException::class];
        yield '401 wrong environment' => [401, 'authentication_error', 'wrong_environment', AuthenticationException::class];
        yield '403 address not allowed' => [403, 'permission_error', 'ip_not_allowed', PermissionException::class];
        yield '403 account restricted' => [403, 'permission_error', 'account_restricted', PermissionException::class];
    }

    /**
     * A key that doesn't work says why: what a setup screen shows.
     *
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('refusals')]
    public function testRefusedKeySaysWhy(int $status, string $type, string $code, string $exception): void
    {
        $this->http->queueError($status, $type, $code);

        try {
            $this->account->retrieve();
            self::fail('Expected a ' . $exception . '.');
        } catch (AuthenticationException|PermissionException $e) {
            self::assertInstanceOf($exception, $e);
            self::assertSame($code, $e->errorCode);
            self::assertSame($status, $e->httpStatus);
        }
        self::assertCount(1, $this->http->requests, 'not retried');
    }

    public function testServerErrorIsRetried(): void
    {
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueError(500, 'api_error', 'internal_error');

        $this->expectException(ApiErrorException::class);
        try {
            $this->account->retrieve();
        } finally {
            self::assertCount(3, $this->http->requests);
        }
    }
}

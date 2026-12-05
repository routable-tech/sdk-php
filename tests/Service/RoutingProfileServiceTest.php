<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Exception\PermissionException;
use Routable\Internal\Requester;
use Routable\Resource\RoutingProfile;
use Routable\RoutableClient;
use Routable\Service\RoutingProfileService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class RoutingProfileServiceTest extends ApiTestCase
{
    private RoutingProfileService $profiles;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->profiles = new RoutingProfileService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('routing_profile'), Fixture::json('routing_profile_minimal')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->profiles->list(['limit' => 2]);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/routing-profiles?limit=2', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertNull($request->header('Idempotency-Key'));
        self::assertTrue($page->hasMore);
        self::assertSame(['rp_9xK2mN4pQ7rS1tUv3wY6zB8c', 'rp_Min1mal0000000000000000'], array_map(static fn(RoutingProfile $p) => $p->id, $page->data));

        $ids = array_map(static fn(RoutingProfile $p) => $p->id, iterator_to_array($page->autoPaging(), false));
        self::assertSame(['rp_9xK2mN4pQ7rS1tUv3wY6zB8c', 'rp_Min1mal0000000000000000'], $ids);
        self::assertSame('/routing-profiles?starting_after=rp_Min1mal0000000000000000&limit=2', self::pathOf($this->http->lastRequest()->url));
    }

    public function testListWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->profiles->list();

        self::assertSame('/routing-profiles', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->isEmpty());
    }

    public function testListWithABadLimit(): void
    {
        $this->http->queueError(400, 'invalid_request_error', 'invalid_request', 'limit');

        try {
            $this->profiles->list(['limit' => 500]);
            self::fail('Expected an InvalidRequestException.');
        } catch (InvalidRequestException $e) {
            self::assertSame('limit', $e->param);
        }
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('routing_profile'), ['ETag' => '"4"']);

        $profile = $this->profiles->retrieve('rp_9xK2mN4pQ7rS1tUv3wY6zB8c');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/routing-profiles/rp_9xK2mN4pQ7rS1tUv3wY6zB8c', self::pathOf($request->url));
        self::assertSame('Bearer ' . self::API_KEY, $request->header('Authorization'));
        self::assertSame('application/json', $request->header('Accept'));
        self::assertSame('rp_9xK2mN4pQ7rS1tUv3wY6zB8c', $profile->id);
    }

    public function testRetrieveEscapesTheId(): void
    {
        $this->http->queueJson(200, Fixture::json('routing_profile'));

        $this->profiles->retrieve('rp_a/b?c');

        self::assertSame('/routing-profiles/rp_a%2Fb%3Fc', self::pathOf($this->http->lastRequest()->url));
    }

    public function testRetrieveUnknown(): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        $this->expectException(NotFoundException::class);
        $this->profiles->retrieve('rp_doesNotExist');
    }

    public function testKeyWithoutRoutingRead(): void
    {
        $this->http->queueError(403, 'permission_error', 'insufficient_permissions');

        $this->expectException(PermissionException::class);
        $this->profiles->list();
    }

    public function testEmptyIdIsRefusedBeforeSending(): void
    {
        try {
            $this->profiles->retrieve(' ');
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`id` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Support;

use Routable\Exception\TransportException;
use Routable\Http\HttpClient;
use Routable\Http\Request;
use Routable\Http\Response;

/**
 * An {@see HttpClient} that answers from a queue and records every request.
 *
 * ```php
 * $http = new FakeHttpClient();
 * $http->queueJson(201, Fixture::json('payment_created'));
 * $http->queueTransportError();
 * // … call the SDK …
 * self::assertSame('POST', $http->lastRequest()->method);
 * ```
 *
 * Sending with an empty queue fails the test (an unexpected request).
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<Request> Every request sent, in order. */
    public array $requests = [];

    /** @var list<Response|TransportException> */
    private array $queue = [];

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException(\sprintf('Unexpected request %s %s: the response queue is empty.', $request->method, $request->url));
        }
        if ($next instanceof TransportException) {
            throw $next;
        }

        return $next;
    }

    public function queue(Response|TransportException ...$responses): self
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }

        return $this;
    }

    /**
     * Queues a JSON response.
     *
     * @param array<mixed>|string   $body    Encoded as JSON when an array; sent as is when a string.
     * @param array<string, string> $headers
     */
    public function queueJson(int $status, array|string $body, array $headers = []): self
    {
        $encoded = \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        return $this->queue(new Response($status, ['Content-Type' => 'application/json', 'Request-Id' => 'req_fake000000000000000000000'] + $headers, $encoded));
    }

    /**
     * Queues an API error response, shaped like the API's `ErrorResponse`.
     *
     * @param array<string, string> $headers
     */
    public function queueError(int $status, string $type, string $code, ?string $param = null, array $headers = []): self
    {
        $error = ['type' => $type, 'code' => $code, 'message' => 'Fake ' . $code . '.', 'request_id' => 'req_err0000000000000000000000'];
        if ($param !== null) {
            $error['param'] = $param;
        }

        return $this->queueJson($status, ['error' => $error], $headers);
    }

    public function queueTransportError(string $message = 'Connection reset by peer'): self
    {
        return $this->queue(new TransportException($message));
    }

    public function lastRequest(): Request
    {
        $last = end($this->requests);
        if ($last === false) {
            throw new \LogicException('No request was sent.');
        }

        return $last;
    }

    /**
     * The decoded JSON body of the last request; null when it had none.
     *
     * @return array<mixed>|null
     */
    public function lastJsonBody(): ?array
    {
        $body = $this->lastRequest()->body;
        if ($body === null) {
            return null;
        }
        $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);

        return \is_array($decoded) ? $decoded : throw new \LogicException('The body is not a JSON object or array.');
    }

    /**
     * Responses still queued (assert 0 to check every queued response was used).
     */
    public function pending(): int
    {
        return \count($this->queue);
    }
}

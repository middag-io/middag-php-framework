<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Middag\Framework\Http\Request\RequestPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The single source of truth for request input: merges query + body (+ JSON),
 * decodes JSON strictly (a JsonException), trims, and normalises blank strings to null.
 *
 * @internal
 */
#[CoversClass(RequestPayload::class)]
final class RequestPayloadTest extends TestCase
{
    #[Test]
    public function mergesQueryStringWithFormBodyForNonJsonRequests(): void
    {
        $request = Request::create('/form?a=1', 'POST', ['b' => '2']);

        $this->assertSame(['a' => '1', 'b' => '2'], RequestPayload::extract($request));
    }

    #[Test]
    public function mergesQueryStringWithDecodedJsonBody(): void
    {
        $request = $this->jsonRequest('/api?page=2', (string) json_encode(['name' => 'Ada']));

        $this->assertSame(['page' => '2', 'name' => 'Ada'], RequestPayload::extract($request));
    }

    #[Test]
    public function jsonBodyOverridesCollidingQueryKeys(): void
    {
        $request = $this->jsonRequest('/api?name=query', (string) json_encode(['name' => 'body']));

        $this->assertSame(['name' => 'body'], RequestPayload::extract($request));
    }

    #[Test]
    public function anEmptyBodyFallsBackToTheQueryString(): void
    {
        $request = $this->jsonRequest('/api?page=2', '');

        $this->assertSame(['page' => '2'], RequestPayload::extract($request));
    }

    #[Test]
    public function aJsonBodyThatIsNotAnArrayIsAJsonException(): void
    {
        $request = $this->jsonRequest('/api?q=1', '"just-a-string"');

        $this->expectException(JsonException::class);

        RequestPayload::extract($request);
    }

    /**
     * FW-019, security: a body that is not valid JSON is never dropped silently
     * (the action would validate the query string alone); it is Symfony's
     * `JsonException`, a `RequestExceptionInterface` that the kernel makes a 400.
     */
    #[Test]
    public function malformedJsonBodyIsAJsonException(): void
    {
        $request = $this->jsonRequest('/api', '{ not valid json');

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('Could not decode request body.');

        RequestPayload::extract($request);
    }

    #[Test]
    public function aJsonExceptionIsARequestExceptionTheKernelAnswersWith400(): void
    {
        $this->assertInstanceOf(RequestExceptionInterface::class, new JsonException('x'));
    }

    #[Test]
    public function normalisesBlankStringsToNullRecursively(): void
    {
        $request = Request::create('/form', 'POST', [
            'name' => '',
            'kept' => 'value',
            'nested' => ['x' => '', 'y' => 'keep'],
        ]);

        $result = RequestPayload::extract($request);

        $this->assertNull($result['name']);
        $this->assertSame('value', $result['kept']);
        $this->assertNull($result['nested']['x']);
        $this->assertSame('keep', $result['nested']['y']);
    }

    private function jsonRequest(string $uri, string $body): Request
    {
        return Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    }
}

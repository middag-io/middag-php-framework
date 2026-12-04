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

        $this->assertSame(['b' => '2', 'a' => '1'], RequestPayload::extract($request));
    }

    #[Test]
    public function mergesQueryStringWithDecodedJsonBody(): void
    {
        $request = $this->jsonRequest('/api?page=2', (string) json_encode(['name' => 'Ada']));

        $this->assertSame(['name' => 'Ada', 'page' => '2'], RequestPayload::extract($request));
    }

    #[Test]
    public function jsonBodyOverridesCollidingQueryKeys(): void
    {
        $request = $this->jsonRequest('/api?name=query', (string) json_encode(['name' => 'body']));

        $this->assertSame(['name' => 'body'], RequestPayload::extract($request));
    }

    #[Test]
    public function theBodyWinsAndListsItsKeysBeforeTheQueryOnes(): void
    {
        $request = Request::create('/form?page=2&name=query', 'POST', ['name' => 'body', 'extra' => 'x']);

        $input = RequestPayload::extract($request);

        $this->assertSame(['name' => 'body', 'extra' => 'x', 'page' => '2'], $input);
        $this->assertSame(['name', 'extra', 'page'], array_keys($input));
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

    #[Test]
    public function nulAndTheLateInvisibleCharactersAreTrimmed(): void
    {
        $this->assertSame("a\0b", RequestPayload::trim("\0a\0b\0"));
        $this->assertSame('y', RequestPayload::trim("\u{2065}y\u{2065}"));
        $this->assertSame('z', RequestPayload::trim("\v z \v"));
    }

    #[Test]
    public function aLongRunOfWhitespaceIsTrimmedInLinearTime(): void
    {
        $previous = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '5000');

        try {
            $trimmed = RequestPayload::trim('a' . str_repeat(' ', 20000) . "b\u{00A0}");
        } finally {
            ini_set('pcre.jit', (string) $previous[0]);
            ini_set('pcre.backtrack_limit', (string) $previous[1]);
        }

        // The trailing no-break space is gone: the trim did not fall back to trim().
        $this->assertSame(20002, strlen($trimmed));
    }

    #[Test]
    public function anExceptPatternIsAnchoredAndAStarMatchesAcrossDots(): void
    {
        $request = Request::create('/x', 'POST', ['user' => ['password' => ' a '], 'xpassword' => ' b ', 'passwordx' => ' c ', 'a.b' => ' d ']);

        $this->assertSame(
            ['user' => ['password' => ' a '], 'xpassword' => 'b', 'passwordx' => 'c', 'a.b' => 'd'],
            RequestPayload::extract($request, ['user.*', 'password']),
        );
        $this->assertSame(['user' => ["a\nb" => ' keep ']], RequestPayload::extract(Request::create('/x', 'POST', ['user' => ["a\nb" => ' keep ']]), ['user.*']));
        $this->assertSame(['a_b' => ' d ', 'axb' => 'e'], RequestPayload::extract(Request::create('/x', 'POST', ['a_b' => ' d ', 'axb' => ' e ']), ['a_b']));
    }

    private function jsonRequest(string $uri, string $body): Request
    {
        return Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    }
}

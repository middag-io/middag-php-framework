<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client;

use ArrayIterator;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Observability\RequestId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[CoversClass(RequestIdHttpClient::class)]
final class RequestIdHttpClientTest extends TestCase
{
    /**
     * @param array<string, mixed> $options
     * @param list<string>         $expected
     */
    #[Test]
    #[DataProvider('calls')]
    public function theCallCarriesTheId(?string $id, array $options, array $expected): void
    {
        $sent = [];
        $requestId = new RequestId();
        $requestId->set($id);
        $client = new RequestIdHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = $options['headers'];

            return new MockResponse('ok');
        }), $requestId);

        self::assertSame('ok', $client->withOptions(['headers' => ['X-Default' => '1']])->request('GET', 'https://api.example.org/', $options)->getContent());
        self::assertContains('X-Default: 1', $sent);
        self::assertSame($expected, array_values(array_filter($sent, static fn (string $header): bool => stripos($header, 'x-request-id') === 0 || stripos($header, 'x-own') === 0)));
    }

    /**
     * @return iterable<string, array{null|string, array<string, mixed>, list<string>}>
     */
    public static function calls(): iterable
    {
        yield 'no header of the caller' => ['r-1', [], ['X-Request-Id: r-1']];

        yield 'other headers, by name' => ['r-1', ['headers' => ['X-Own' => 'a']], ['X-Own: a', 'X-Request-Id: r-1']];

        yield 'other headers, as text' => ['r-1', ['headers' => ['X-Own: a']], ['X-Own: a', 'X-Request-Id: r-1']];

        yield 'other headers, from an iterator' => ['r-1', ['headers' => new ArrayIterator(['X-Own' => 'a'])], ['X-Own: a', 'X-Request-Id: r-1']];

        yield 'the one of the caller stays' => ['r-1', ['headers' => ['x-request-id' => 'mine']], ['x-request-id: mine']];

        yield 'the one of the caller stays, as text' => ['r-1', ['headers' => ['X-Request-Id: mine']], ['X-Request-Id: mine']];

        yield 'with no id nothing is sent' => [null, [], []];
    }
}

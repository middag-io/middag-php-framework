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

use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;

/**
 * What a redirect leaves for the retry that comes after it, with the real
 * `RetryableHttpClient` over the guarded client. The times are the ones the
 * transport reports, so no test here waits.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
final class RetryAfterARedirectTest extends TestCase
{
    private const string FIRST = 'one.example';

    private const string SECOND = 'two.example';

    /** @var list<array{string, float}> the URL and the time limit of each request that reached the transport */
    private array $reached = [];

    /**
     * `max_duration` is the time of the whole call. Of 10 s, the redirect took 6
     * and the second address 2, so the retry has 2 s, and not 8.
     *
     * @param array<string, mixed> $clientOptions
     * @param array<string, mixed> $requestOptions
     */
    #[Test]
    #[DataProvider('timeLimits')]
    public function theTimeOfTheRedirectIsNotGivenBackToTheRetry(array $clientOptions, array $requestOptions): void
    {
        $client = $this->client([
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://' . self::SECOND . '/b', 'total_time' => 6.0]),
            new MockResponse('', ['http_code' => 503, 'total_time' => 2.0]),
            new MockResponse('recovered'),
        ])->withOptions($clientOptions);

        self::assertSame(200, $client->request('GET', 'https://' . self::FIRST . '/a', $requestOptions)->getStatusCode());

        self::assertSame(['https://one.example/a', 'https://two.example/b', 'https://one.example/a'], array_column($this->reached, 0));
        [$first, $second, $retry] = array_column($this->reached, 1);
        self::assertSame(10.0, $first);
        self::assertEqualsWithDelta(4.0, $second, 0.5);
        self::assertLessThanOrEqual(2.0, $retry, 'The time limit started again after the redirect.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function timeLimits(): iterable
    {
        yield 'the limit of the request' => [[], ['max_duration' => 10.0]];

        yield 'the limit of the client' => [['max_duration' => 10.0], []];
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function client(array $responses): RetryableHttpClient
    {
        $transport = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->reached[] = [$url, (float) ($options['max_duration'] ?? 0.0)];

            return array_shift($responses) ?? self::fail('One request more than expected.');
        });

        return new RetryableHttpClient(
            new GuardedHttpClient($transport, new ScriptedGuard([self::FIRST => '93.184.216.34', self::SECOND => '93.184.216.34'])),
            new GenericRetryStrategy(delayMs: 1),
        );
    }
}

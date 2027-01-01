<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client;

use Closure;
use Middag\Framework\Http\Client\FinalRefusalRetryStrategy;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\LimitedRetryHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\ServerProcess;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The repetition that a client turns on: none without a strategy, at most three
 * attempts, a write only with its key, and a wait that ends.
 *
 * @internal
 */
#[CoversClass(LimitedRetryHttpClient::class)]
#[CoversClass(FinalRefusalRetryStrategy::class)]
#[CoversClass(HttpClientFactory::class)]
#[CoversClass(GuardedHttpClient::class)]
final class HttpRetryTest extends TestCase
{
    private LocalServer $server;

    private ScriptedGuard $guard;

    protected function setUp(): void
    {
        $this->server = new LocalServer();

        if (!$this->server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $this->guard = new ScriptedGuard(['retry.pin.invalid' => '127.0.0.1']);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function withoutAStrategyThereIsNoRetry(): void
    {
        $response = $this->client(false)->request('GET', $this->flaky(uniqid('a'), 503, 1, 0));

        self::assertSame(503, $response->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    #[Test]
    public function a503WithRetryAfterIsRetriedUntilItRecovers(): void
    {
        $response = $this->client(true)->request('GET', $this->flaky(uniqid('b'), 503, 1, 0));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('recovered', $response->getContent());
        self::assertCount(2, $this->server->requests());
    }

    #[Test]
    #[DataProvider('writes')]
    public function aWriteWithNoKeyIsNotRepeated(string $method): void
    {
        $response = $this->client(true)->request($method, $this->flaky(uniqid('c'), 503, 1, 0), ['body' => 'x']);

        self::assertSame(503, $response->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writes(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }
    }

    /**
     * @param array<int|string, string> $headers
     */
    #[Test]
    #[DataProvider('keys')]
    public function aWriteIsRepeatedOnlyWithAKeyOfItsOwn(array $headers, int $requests): void
    {
        $this->client(true)->request('POST', $this->flaky(uniqid('d'), 503, 1, 0), ['body' => 'x', 'headers' => $headers])->getStatusCode();

        self::assertCount($requests, $this->server->requests());
    }

    /**
     * @return iterable<string, array{array<int|string, string>, int}>
     */
    public static function keys(): iterable
    {
        yield 'by name' => [['Idempotency-Key' => 'order-1'], 2];

        yield 'in another case' => [['idempotency-key' => 'order-1'], 2];

        yield 'as a line' => [['Idempotency-Key: order-1'], 2];

        yield 'empty' => [['Idempotency-Key' => ''], 1];

        yield 'another header' => [['X-Key' => 'order-1'], 1];
    }

    #[Test]
    public function aKeyGivenToEveryRequestOfTheClientIsNotAKeyOfTheRequest(): void
    {
        $client = $this->client(true)->withOptions(['headers' => ['Idempotency-Key' => 'the same for all']]);

        self::assertSame(503, $client->request('POST', $this->flaky(uniqid('e'), 503, 1, 0), ['body' => 'x'])->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    #[Test]
    public function aGetIsRetriedOnA500(): void
    {
        $response = $this->client(true)->request('GET', $this->flaky(uniqid('f'), 500, 1));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->server->requests());
    }

    /**
     * The server accepts the connection and closes it with no answer: the request may have been processed.
     *
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('lostAnswers')]
    public function aLostAnswerIsAskedAgainForAReadAndForAWriteWithAKey(string $method, array $headers, int $expected): void
    {
        $connections = $this->withResetServer(function (int $port) use ($method, $headers): void {
            try {
                $this->client(true, new GenericRetryStrategy([0, 503], delayMs: 1))->request($method, 'https://retry.pin.invalid:' . $port . '/', ['headers' => $headers])->getStatusCode();
                self::fail('The connection must fail.');
            } catch (TransportExceptionInterface) {
                // expected
            }
        });

        self::assertSame($expected, $connections);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int}>
     */
    public static function lostAnswers(): iterable
    {
        yield 'a read' => ['GET', [], 3];

        yield 'a write' => ['POST', [], 1];

        yield 'a write with a key' => ['POST', ['Idempotency-Key' => 'order-1'], 3];
    }

    #[Test]
    #[DataProvider('longWaits')]
    public function aWaitThatDoesNotFitGivesTheAnswerThatArrived(string $retryAfter, int $delayMs, ?float $maxDuration): void
    {
        $sent = 0;
        $transport = new MockHttpClient(static function () use (&$sent, $retryAfter): MockResponse {
            ++$sent;

            return new MockResponse('busy', ['http_code' => 429, 'primary_ip' => '93.184.216.34', 'response_headers' => '' === $retryAfter ? [] : ['Retry-After: ' . $retryAfter]]);
        });
        $client = $this->retrying(new GuardedHttpClient($transport, new ScriptedGuard(['one.example' => '93.184.216.34'])), new GenericRetryStrategy(delayMs: $delayMs, jitter: 0.0));

        $response = $client->request('GET', 'https://one.example/', null === $maxDuration ? [] : ['max_duration' => $maxDuration]);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('' === $retryAfter ? [] : [$retryAfter], $response->getHeaders(false)['retry-after'] ?? []);
        self::assertSame(1, $sent);
    }

    /**
     * @return iterable<string, array{string, int, ?float}>
     */
    public static function longWaits(): iterable
    {
        yield 'the other system asks for a minute' => ['60', 1, null];

        yield 'it asks for a date' => ['Fri, 31 Dec 2100 23:59:59 GMT', 1, null];

        yield 'it asks for more than what is left' => ['6', 1, 5.0];

        yield 'the strategy waits for a minute' => ['', 60_000, null];
    }

    /**
     * The first wait fits and the second does not, because the first one counts.
     */
    #[Test]
    public function anEarlierWaitCountsInWhatIsLeft(): void
    {
        $start = microtime(true);
        $response = $this->client(true)->request('GET', $this->flaky(uniqid('w'), 503, 99, 1), ['max_duration' => 1.8]);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['1'], $response->getHeaders(false)['retry-after']);
        self::assertCount(2, $this->server->requests());
        self::assertLessThan(1.6, microtime(true) - $start);
    }

    #[Test]
    public function thereAreAtMostThreeAttempts(): void
    {
        $response = $this->client(true)->request('GET', $this->flaky(uniqid('g'), 503, 99, 0), ['max_retries' => 9]);

        self::assertSame(503, $response->getStatusCode());
        self::assertCount(3, $this->server->requests(), 'Three attempts in total, whatever is asked for.');

        $this->expectException(ServerExceptionInterface::class);
        $response->getContent();
    }

    #[Test]
    public function fewerAttemptsMayBeAskedFor(): void
    {
        $this->client(true)->request('GET', $this->flaky(uniqid('h'), 503, 99, 0), ['max_retries' => 1])->getStatusCode();

        self::assertCount(2, $this->server->requests());
    }

    private function client(bool $retry, ?GenericRetryStrategy $strategy = null): HttpClientInterface
    {
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $this->guard);

        return $retry ? $this->retrying($client, $strategy ?? new GenericRetryStrategy(delayMs: 1)) : $client;
    }

    /**
     * The retry layer of {@see HttpClientFactory::create()}, with more retries than it allows.
     */
    private function retrying(HttpClientInterface $client, GenericRetryStrategy $strategy): HttpClientInterface
    {
        return (new ReflectionMethod(HttpClientFactory::class, 'retrying'))->invoke(null, $client, $strategy, 9);
    }

    private function flaky(string $id, int $fail, int $times, ?int $retryAfter = null): string
    {
        return $this->server->url('/flaky?id=' . $id . '&fail=' . $fail . '&times=' . $times . (null === $retryAfter ? '' : '&retry_after=' . $retryAfter), 'retry.pin.invalid');
    }

    /**
     * @param Closure(int): void $run
     *
     * @return int the number of connections the server accepted
     */
    private function withResetServer(Closure $run): int
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'mfw-reset-');
        $port = ServerProcess::freePort();
        $server = new ServerProcess([\PHP_BINARY, __DIR__ . '/Support/reset_server.php', (string) $port, $log], $port);
        $tls = ServerProcess::tlsInFrontOf($port);

        try {
            $count = static fn (): int => \count(file($log, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: []);

            // The readiness probe is a connection too: wait for it to be logged, then count from there.
            for ($i = 0; $i < 100 && $count() < 1; ++$i) {
                usleep(20_000);
            }
            $baseline = $count();
            $run($tls->port);

            return $count() - $baseline;
        } finally {
            $tls->stop();
            $server->stop();
            @unlink($log);
        }
    }
}

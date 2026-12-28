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

use Closure;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\ServerProcess;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Retry is Symfony's `RetryableHttpClient`: none without a strategy, and with
 * `GenericRetryStrategy` a 503 with `Retry-After` is retried while a POST is
 * not retried on 500, 504 or a transport error after the connection, but is
 * retried on a DNS failure or a refused connection (Symfony retries when
 * `primary_ip` is empty).
 *
 * @internal
 */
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
    public function aPostIsRetriedOnA503(): void
    {
        $response = $this->client(true)->request('POST', $this->flaky(uniqid('c'), 503, 1, 0), ['body' => 'x']);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->server->requests());
    }

    #[Test]
    public function aPostIsNotRetriedOnA500(): void
    {
        $response = $this->client(true)->request('POST', $this->flaky(uniqid('d'), 500, 1), ['body' => 'x']);

        self::assertSame(500, $response->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    #[Test]
    public function aPostIsNotRetriedOnA504(): void
    {
        $response = $this->client(true)->request('POST', $this->flaky(uniqid('e'), 504, 1), ['body' => 'x']);

        self::assertSame(504, $response->getStatusCode());
        self::assertCount(1, $this->server->requests());
    }

    #[Test]
    public function aGetIsRetriedOnA500(): void
    {
        $response = $this->client(true)->request('GET', $this->flaky(uniqid('f'), 500, 1));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->server->requests());
    }

    #[Test]
    public function aPostIsNotRetriedOnATransportError(): void
    {
        // The server accepts the connection and closes it with no answer: the request may have been processed.
        $connections = $this->withResetServer(function (int $port): void {
            $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), new ScriptedGuard(['down.pin.invalid' => '127.0.0.1'])), new GenericRetryStrategy(delayMs: 1), 3);

            try {
                $client->request('POST', 'https://down.pin.invalid:' . $port . '/', ['body' => 'x'])->getStatusCode();
                self::fail('The connection must fail.');
            } catch (TransportExceptionInterface) {
                // expected
            }
        });

        self::assertSame(1, $connections, 'A POST must not be retried on a transport error.');
    }

    #[Test]
    public function aGetIsRetriedOnATransportError(): void
    {
        $connections = $this->withResetServer(function (int $port): void {
            $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), new ScriptedGuard(['down.pin.invalid' => '127.0.0.1'])), new GenericRetryStrategy(delayMs: 1), 2);

            try {
                $client->request('GET', 'https://down.pin.invalid:' . $port . '/')->getStatusCode();
                self::fail('The connection must fail.');
            } catch (TransportExceptionInterface) {
                // expected
            }
        });

        self::assertSame(3, $connections, 'The first attempt plus two retries.');
    }

    #[Test]
    public function aPostIsRetriedOnARefusedConnection(): void
    {
        // Nothing listens on the pinned address: the connection is refused before it is made, so primary_ip is empty.
        $guard = new ScriptedGuard(['refused.pin.invalid' => '127.0.0.1']);
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard), new GenericRetryStrategy(delayMs: 1), 2);

        try {
            $client->request('POST', 'https://refused.pin.invalid:' . ServerProcess::freePort() . '/', ['body' => 'x'])->getStatusCode();
            self::fail('The connection must be refused.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertCount(3, $guard->pinned, 'A POST is retried on a refused connection: the first attempt plus two retries.');
    }

    #[Test]
    public function aPostIsRetriedOnADnsFailure(): void
    {
        // The native transport cannot resolve the name (the guard is not in the stack): primary_ip is empty.
        $counter = new class(HttpClient::create(TestCertificate::trusted())) implements HttpClientInterface {
            public int $attempts = 0;

            public function __construct(private readonly HttpClientInterface $inner) {}

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                ++$this->attempts;

                return $this->inner->request($method, $url, $options);
            }

            public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
            {
                return $this->inner->stream($responses, $timeout);
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
        $client = new RetryableHttpClient($counter, new GenericRetryStrategy(delayMs: 1), 2);

        try {
            $client->request('POST', 'https://no-such-host.invalid/', ['body' => 'x', 'timeout' => 5])->getStatusCode();
            self::fail('The name must not resolve.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertSame(3, $counter->attempts, 'A POST is retried on a DNS failure: the first attempt plus two retries (maxRetries + 1).');
    }

    #[Test]
    public function theRetriesAreCappedByMaxRetries(): void
    {
        $response = $this->client(true)->request('GET', $this->flaky(uniqid('g'), 503, 99, 0));

        self::assertSame(503, $response->getStatusCode());
        self::assertCount(4, $this->server->requests(), 'The first attempt plus three retries.');

        $this->expectException(ServerExceptionInterface::class);
        $response->getContent();
    }

    private function client(bool $retry): HttpClientInterface
    {
        $client = new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $this->guard);

        return $retry ? new RetryableHttpClient($client, new GenericRetryStrategy(delayMs: 1), 3) : $client;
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

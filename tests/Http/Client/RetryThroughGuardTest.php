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

use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\DestinationGuardInterface;
use Middag\Framework\Http\Client\FinalRefusalRetryStrategy;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\RefusedDestinationException;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The guard sits inside the retry decorator: every retry attempt is checked
 * and pinned again, and a `Retry-After` header beats the strategy delay.
 *
 * @internal
 */
#[CoversClass(FinalRefusalRetryStrategy::class)]
#[CoversClass(RefusedDestinationException::class)]
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(HttpClientFactory::class)]
final class RetryThroughGuardTest extends TestCase
{
    private LocalServer $server;

    protected function setUp(): void
    {
        $this->server = new LocalServer();

        if (!$this->server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function everyRetryAttemptIsPinnedAgain(): void
    {
        $guard = new ScriptedGuard(['retry.pin.invalid' => '127.0.0.1']);
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard), new GenericRetryStrategy(delayMs: 1), 3);

        $response = $client->request('GET', $this->server->url('/flaky?id=' . uniqid('h') . '&times=2&retry_after=0', 'retry.pin.invalid'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['retry.pin.invalid', 'retry.pin.invalid', 'retry.pin.invalid'], $guard->pinned);
        self::assertCount(3, $this->server->requests());
    }

    #[Test]
    public function aRetryToADestinationThatTurnedPrivateIsRefused(): void
    {
        // The first answer is public-by-script (the loopback server), the retry gets a refusal.
        $guard = (new ScriptedGuard(['retry.pin.invalid' => '127.0.0.1']))
            ->overridePin(static function (int $call): ?string {
                if ($call >= 1) {
                    throw new TransportException('Host "retry.pin.invalid" is blocked.');
                }

                return null;
            });
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard), new GenericRetryStrategy(delayMs: 1), 3);

        try {
            $client->request('GET', $this->server->url('/flaky?id=' . uniqid('i') . '&times=1&retry_after=0', 'retry.pin.invalid'))->getStatusCode();
            self::fail('The retry must be refused.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertCount(1, $this->server->requests(), 'The retry reached the server.');
    }

    #[Test]
    public function theFactoryStackRefusesAPrivateDestinationOnEveryAttempt(): void
    {
        $client = HttpClientFactory::create(retry: new GenericRetryStrategy(delayMs: 1));

        try {
            $client->request('GET', $this->server->url('/status/503'))->getStatusCode();
            self::fail('The destination must be refused.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        self::assertSame([], $this->server->requests());
    }

    /**
     * The answer of the first server is what sends the call to a refused
     * address, and asking it again gives the same answer. A refusal is final on
     * a redirect as it is on the first request.
     */
    #[Test]
    #[DataProvider('refusedRedirects')]
    public function aRefusedRedirectIsNotAskedAgain(string $from, string $to, string $reason): void
    {
        $reached = [];
        $transport = new MockHttpClient(static function (string $method, string $url) use (&$reached, $to): MockResponse {
            $reached[] = $url;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => $to, 'primary_ip' => '93.184.216.34']);
        });

        try {
            $this->factoryStack($transport)->request('GET', $from)->getStatusCode();
            self::fail('The redirect must be refused.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString($reason, $transportException->getMessage());
        }

        self::assertSame([$from], $reached);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedRedirects(): iterable
    {
        yield 'to a private address' => ['https://one.example/a', 'https://10.0.0.1/b', 'Host "10.0.0.1" is blocked'];

        yield 'from HTTPS to HTTP' => ['https://one.example/a', 'http://one.example/b', 'leaves HTTPS for HTTP'];

        yield 'to a host that is not a valid name' => ['https://one.example/a', 'https://two%20three.example/b', 'is not a valid host name'];
    }

    /**
     * The transport reports the address after it connected, with the real one.
     */
    #[Test]
    public function aRefusedConnectedAddressIsNotAskedAgain(): void
    {
        $guard = new class implements DestinationGuardInterface {
            public int $refusals = 0;

            public function pin(string $host, string $url): string
            {
                return '127.0.0.1';
            }

            public function assertConnected(string $ip, string $url): void
            {
                ++$this->refusals;

                throw new TransportException(sprintf('IP "%s" is blocked.', $ip));
            }
        };

        try {
            $this->retrying(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard))->request('GET', $this->server->url('/ok', 'retry.pin.invalid'))->getStatusCode();
            self::fail('The connection must be refused.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('IP "127.0.0.1" is blocked', $transportException->getMessage());
        }

        self::assertSame(1, $guard->refusals);
    }

    /**
     * The control: a failure of the network after a redirect is still retried.
     */
    #[Test]
    public function aNetworkFailureAfterARedirectIsRetried(): void
    {
        $responses = [
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://one.example/b', 'primary_ip' => '93.184.216.34']),
            new MockResponse('', ['error' => 'Connection reset by peer', 'primary_ip' => '93.184.216.34']),
            new MockResponse('recovered', ['primary_ip' => '93.184.216.34']),
        ];

        self::assertSame('recovered', $this->factoryStack(new MockHttpClient($responses))->request('GET', 'https://one.example/a')->getContent());
    }

    #[Test]
    public function retryAfterWinsOverTheStrategyDelay(): void
    {
        $guard = new ScriptedGuard(['retry.pin.invalid' => '127.0.0.1']);
        // A strategy that would wait a minute; the server says "now".
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(TestCertificate::trusted()), $guard), new GenericRetryStrategy(delayMs: 60_000, jitter: 0.0), 1);

        $start = microtime(true);
        $response = $client->request('GET', $this->server->url('/flaky?id=' . uniqid('j') . '&times=1&retry_after=0', 'retry.pin.invalid'));

        self::assertSame(200, $response->getStatusCode());
        self::assertLessThan(10.0, microtime(true) - $start);
    }

    private function factoryStack(HttpClientInterface $transport): HttpClientInterface
    {
        return $this->retrying(new GuardedHttpClient($transport, new DefaultDestinationGuard(static fn (): string => '93.184.216.34')));
    }

    /**
     * The retry layer of {@see HttpClientFactory::create()}, over a client of the test.
     */
    private function retrying(HttpClientInterface $client): HttpClientInterface
    {
        $retrying = (new ReflectionMethod(HttpClientFactory::class, 'retrying'))->invoke(null, $client, new GenericRetryStrategy(delayMs: 1), 3);
        self::assertInstanceOf(HttpClientInterface::class, $retrying);

        return $retrying;
    }
}

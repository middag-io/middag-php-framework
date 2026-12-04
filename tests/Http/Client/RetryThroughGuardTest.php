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
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The guard sits inside the retry decorator: every retry attempt is checked
 * and pinned again, and a `Retry-After` header beats the strategy delay.
 *
 * @internal
 */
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
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(), $guard), new GenericRetryStrategy(delayMs: 1), 3);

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
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(), $guard), new GenericRetryStrategy(delayMs: 1), 3);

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

    #[Test]
    public function retryAfterWinsOverTheStrategyDelay(): void
    {
        $guard = new ScriptedGuard(['retry.pin.invalid' => '127.0.0.1']);
        // A strategy that would wait a minute; the server says "now".
        $client = new RetryableHttpClient(new GuardedHttpClient(HttpClient::create(), $guard), new GenericRetryStrategy(delayMs: 60_000, jitter: 0.0), 1);

        $start = microtime(true);
        $response = $client->request('GET', $this->server->url('/flaky?id=' . uniqid('j') . '&times=1&retry_after=0', 'retry.pin.invalid'));

        self::assertSame(200, $response->getStatusCode());
        self::assertLessThan(10.0, microtime(true) - $start);
    }
}

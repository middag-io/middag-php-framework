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
use Middag\Framework\Http\Client\LimitedRetryHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * `HttpClientInterface` is the contract and `createPsr18()` derives the PSR-18
 * client; the standalone stack is retry over guard over transport, and no
 * retry class of the framework exists.
 *
 * @internal
 */
#[CoversClass(HttpClientFactory::class)]
final class HttpClientFactoryContractTest extends TestCase
{
    #[Test]
    public function createReturnsTheSymfonyContract(): void
    {
        self::assertInstanceOf(HttpClientInterface::class, HttpClientFactory::create());
    }

    #[Test]
    public function theDefaultStackIsTheGuardedClientWithNoRetry(): void
    {
        $client = HttpClientFactory::create();

        self::assertInstanceOf(GuardedHttpClient::class, $client);
    }

    #[Test]
    public function aStrategyAddsRetryOutsideTheGuard(): void
    {
        $client = HttpClientFactory::create(retry: new GenericRetryStrategy(), maxRetries: 2);

        self::assertInstanceOf(LimitedRetryHttpClient::class, $client);
        $retryable = (new ReflectionProperty(LimitedRetryHttpClient::class, 'client'))->getValue($client);
        self::assertInstanceOf(RetryableHttpClient::class, $retryable);
        $inner = (new ReflectionProperty(RetryableHttpClient::class, 'client'))->getValue($retryable);
        self::assertInstanceOf(GuardedHttpClient::class, $inner, 'The guard must sit inside the retry decorator.');
    }

    #[Test]
    public function anInternalHostIsNotReachedOverHttp(): void
    {
        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('only HTTPS is allowed');

        HttpClientFactory::create(internalHost: '127.0.0.1')->request('GET', 'http://127.0.0.1:1/');
    }

    #[Test]
    public function theInternalHostIsAnArgumentOfCreateOnly(): void
    {
        $parameters = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(HttpClientFactory::class, 'create'))->getParameters());

        self::assertSame(['options', 'baseUri', 'retry', 'maxRetries', 'internalHost'], $parameters);
        self::assertSame(['create', 'createPsr18'], array_values(array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(HttpClientFactory::class))->getMethods(ReflectionMethod::IS_PUBLIC))));
    }

    #[Test]
    public function aNoPrivateNetworkOptionInTheOptionArrayDoesNotTurnTheGuardOff(): void
    {
        foreach (['allow_private_network' => true, 'internalHost' => 'localhost', 'no_guard' => true] as $key => $value) {
            try {
                $client = HttpClientFactory::create([$key => $value]);
            } catch (Throwable) {
                $this->addToAssertionCount(1); // an unknown option is refused: the guard stays

                continue;
            }

            self::assertInstanceOf(GuardedHttpClient::class, $client, $key);
        }
    }

    #[Test]
    public function createPsr18DerivesAPsr18Client(): void
    {
        $psr = HttpClientFactory::createPsr18(HttpClientFactory::create());

        self::assertInstanceOf(Psr18Client::class, $psr);
        self::assertInstanceOf(ClientInterface::class, $psr);
    }

    #[Test]
    public function thePsr18ClientSendsARealRequest(): void
    {
        $server = new LocalServer();

        if (!$server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        try {
            $psr = HttpClientFactory::createPsr18(HttpClientFactory::create(TestCertificate::trusted(), internalHost: '127.0.0.1'));
            $response = $psr->sendRequest((new Psr18Client())->createRequest('GET', $server->url('/ok')));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('ok', (string) $response->getBody());
        } finally {
            $server->stop();
        }
    }

    #[Test]
    public function thereIsNoRetryPolicyClassOfTheFrameworkLeft(): void
    {
        self::assertFalse(class_exists('Middag\Framework\Http\Retry\RetryPolicy'));
    }
}

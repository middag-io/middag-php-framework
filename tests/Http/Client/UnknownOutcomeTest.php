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

use Middag\Framework\Http\Client\DestinationGuardInterface;
use Middag\Framework\Http\Client\FinalRefusalRetryStrategy;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\LostAnswer;
use Middag\Framework\Http\Client\UnknownOutcomeException;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalProxy;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\ServerProcess;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use ReflectionMethod;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * No answer to a write is "nobody knows", and never "it failed", unless the
 * write did not arrive. Every case is a real connection, but the last ones.
 *
 * @internal
 */
#[CoversClass(UnknownOutcomeException::class)]
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(LostAnswer::class)]
#[CoversClass(FinalRefusalRetryStrategy::class)]
final class UnknownOutcomeTest extends TestCase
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

    /**
     * @param array<string, mixed> $options
     */
    #[Test]
    #[DataProvider('lost')]
    public function aWriteWhoseAnswerIsLostIsUnknown(string $method, array $options, bool $unknown): void
    {
        foreach (self::transports() as $name => $transport) {
            $failure = $this->failure($this->guarded($transport), $method, $this->server->url('/silent', 'api.pin.invalid'), $options);

            self::assertSame($unknown, UnknownOutcomeException::isCauseOf($failure), $name . ': ' . $failure->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function lost(): iterable
    {
        yield 'a POST at the total time' => ['POST', ['body' => 'x', 'max_duration' => 0.5], true];

        yield 'a POST at the time of silence' => ['POST', ['body' => 'x', 'timeout' => 0.5], true];

        yield 'a PUT' => ['PUT', ['body' => 'x', 'max_duration' => 0.5], true];

        yield 'without redirects' => ['POST', ['body' => 'x', 'max_duration' => 0.5, 'max_redirects' => 0], true];

        yield 'a read' => ['GET', ['max_duration' => 0.5], false];
    }

    #[Test]
    public function aWriteThatDidNotArriveFailed(): void
    {
        $closed = 'https://api.pin.invalid:' . ServerProcess::freePort() . '/';

        foreach (self::transports() as $name => $transport) {
            self::assertFalse(UnknownOutcomeException::isCauseOf($this->failure($this->guarded($transport), 'POST', $closed)), $name . ': a refused connection');
        }

        self::assertFalse(UnknownOutcomeException::isCauseOf($this->failure(HttpClientFactory::create(), 'POST', 'https://no-such-host.invalid/')), 'a name that does not resolve');

        if (\extension_loaded('curl')) {
            self::assertFalse(UnknownOutcomeException::isCauseOf($this->failure($this->guarded(new CurlHttpClient()), 'POST', $this->server->url('/ok', 'api.pin.invalid'))), 'a certificate that is not accepted');
        }

        self::assertSame([], $this->server->requests());
    }

    #[Test]
    public function aWriteThatTheProxyDidNotPassOnFailed(): void
    {
        $this->server->stop();
        $proxy = new LocalProxy($this->server);

        try {
            $failure = $this->failure($this->guarded(new CurlHttpClient(TestCertificate::trusted())), 'POST', $this->server->url('/ok', 'api.pin.invalid'), ['proxy' => $proxy->url()]);

            self::assertCount(1, $proxy->tunnels());
            self::assertFalse(UnknownOutcomeException::isCauseOf($failure), $failure->getMessage());
        } finally {
            $proxy->stop();
        }
    }

    #[Test]
    public function aWriteOnAConnectionThatWasKeptOpenIsUnknownToo(): void
    {
        $client = $this->guarded(new CurlHttpClient(TestCertificate::trusted()));
        $client->request('PUT', $this->server->url('/ok', 'api.pin.invalid'))->getContent();

        self::assertTrue(UnknownOutcomeException::isCauseOf($this->failure($client, 'PUT', $this->server->url('/silent', 'api.pin.invalid'), ['max_duration' => 0.5])));
    }

    #[Test]
    #[DataProvider('redirects')]
    public function afterARedirectItIsOfTheMethodThatFollows(int $code, int $maxRedirects, bool $unknown): void
    {
        $to = $this->server->url('/silent', 'api.pin.invalid');
        $url = $this->server->url('/redirect?code=' . $code . '&to=' . rawurlencode($to), 'api.pin.invalid');

        $failure = $this->failure($this->guarded(new CurlHttpClient(TestCertificate::trusted())), 'POST', $url, ['body' => 'x', 'max_duration' => 1.0, 'max_redirects' => $maxRedirects]);

        self::assertCount(2, $this->server->requests());
        self::assertSame($unknown, UnknownOutcomeException::isCauseOf($failure));
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function redirects(): iterable
    {
        yield 'a 307 sends the write again' => [307, 20, true];

        yield 'a 307, on the last hop' => [307, 1, true];

        yield 'a 303 is the answer of the write' => [303, 20, false];

        yield 'a 303, on the last hop' => [303, 1, false];
    }

    #[Test]
    public function aRefusalOfTheGuardIsNotUnknown(): void
    {
        $guard = new class implements DestinationGuardInterface {
            public function pin(string $host, string $url): string
            {
                return '127.0.0.1';
            }

            public function assertConnected(string $ip, string $url): void
            {
                throw new TransportException('refused');
            }
        };

        $failure = $this->failure(new GuardedHttpClient(new CurlHttpClient(TestCertificate::trusted()), $guard), 'POST', $this->server->url('/ok', 'api.pin.invalid'));

        self::assertFalse(UnknownOutcomeException::isCauseOf($failure));
    }

    #[Test]
    public function aStatusIsAnAnswer(): void
    {
        $client = $this->guarded(new CurlHttpClient(TestCertificate::trusted()));

        self::assertFalse(UnknownOutcomeException::isCauseOf($this->failure($client, 'POST', $this->server->url('/drip', 'api.pin.invalid'), ['max_duration' => 0.5])), 'the content was cut after a 200');
        self::assertSame(500, $client->request('POST', $this->server->url('/status/500', 'api.pin.invalid'))->getStatusCode());
    }

    #[Test]
    public function theLayersAroundTheClientKeepIt(): void
    {
        $lost = static fn (): MockResponse => new MockResponse('', ['error' => 'Empty reply from server', 'primary_ip' => '93.184.216.34']);
        $client = new GuardedHttpClient(new MockHttpClient($lost), new ScriptedGuard(['one.example' => '93.184.216.34']));
        $retrying = (new ReflectionMethod(HttpClientFactory::class, 'retrying'))->invoke(null, $client, new GenericRetryStrategy([0], delayMs: 1), 2);
        $psr = HttpClientFactory::createPsr18($client);

        self::assertTrue(UnknownOutcomeException::isCauseOf($this->failure($retrying, 'POST', 'https://one.example/')));
        self::assertTrue(UnknownOutcomeException::isCauseOf($this->failure($retrying, 'POST', 'https://one.example/', ['headers' => ['Idempotency-Key' => 'order-1']])));

        try {
            $psr->sendRequest($psr->createRequest('POST', 'https://one.example/'));
            self::fail('The answer was lost.');
        } catch (NetworkExceptionInterface $networkException) {
            self::assertTrue(UnknownOutcomeException::isCauseOf($networkException));
        }
    }

    /**
     * The retry around the client is the one that ends a silence.
     */
    #[Test]
    #[DataProvider('strategies')]
    public function aSilenceIsUnknownWithTheRetryOnToo(GenericRetryStrategy $strategy): void
    {
        $client = $this->guarded(new CurlHttpClient(TestCertificate::trusted()));
        $retrying = (new ReflectionMethod(HttpClientFactory::class, 'retrying'))->invoke(null, $client, $strategy, 1);
        $url = $this->server->url('/silent', 'api.pin.invalid');

        self::assertTrue(UnknownOutcomeException::isCauseOf($this->failure($retrying, 'POST', $url, ['timeout' => 0.3, 'headers' => ['Idempotency-Key' => 'order-1']])));
        self::assertFalse(UnknownOutcomeException::isCauseOf($this->failure($retrying, 'GET', $url, ['timeout' => 0.3])));
    }

    /**
     * @return iterable<string, array{GenericRetryStrategy}>
     */
    public static function strategies(): iterable
    {
        yield 'that repeats a lost answer' => [new GenericRetryStrategy([0], delayMs: 1)];

        yield 'that does not' => [new GenericRetryStrategy(delayMs: 1)];
    }

    /**
     * @return iterable<string, HttpClientInterface>
     */
    private static function transports(): iterable
    {
        if (\extension_loaded('curl')) {
            yield 'curl' => new CurlHttpClient(TestCertificate::trusted());
        }

        yield 'native' => new NativeHttpClient(TestCertificate::trusted());
    }

    private function guarded(HttpClientInterface $transport): GuardedHttpClient
    {
        return new GuardedHttpClient($transport, new ScriptedGuard(['api.pin.invalid' => '127.0.0.1']));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function failure(HttpClientInterface $client, string $method, string $url, array $options = []): TransportExceptionInterface
    {
        try {
            $client->request($method, $url, $options)->getContent();
        } catch (TransportExceptionInterface $transportException) {
            return $transportException;
        }

        self::fail('The call must not end.');
    }
}

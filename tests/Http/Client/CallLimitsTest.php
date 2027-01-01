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

use InvalidArgumentException;
use Middag\Framework\Http\Client\AnswerTooLargeException;
use Middag\Framework\Http\Client\FinalRefusalRetryStrategy;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\LocalServer;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use Middag\Framework\Tests\Http\Client\Support\TestCertificate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Every call has a limit of time and of size. Without one of its own it has 30
 * seconds in total and 10 MB, and who says how long it waits keeps that time.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(AnswerTooLargeException::class)]
#[CoversClass(FinalRefusalRetryStrategy::class)]
#[CoversClass(HttpClientFactory::class)]
final class CallLimitsTest extends TestCase
{
    private const int TEN_MB = 10 * 1024 * 1024;

    /** @var list<array<string, mixed>> the options of each request that reached the transport */
    private array $reached = [];

    /**
     * @param array<string, mixed> $client
     * @param array<string, mixed> $request
     */
    #[Test]
    #[DataProvider('times')]
    public function theTotalTimeIsThirtySecondsUnlessTheCallSaysItsOwn(array $client, array $request, float $total): void
    {
        $this->client()->withOptions($client)->request('GET', 'https://one.example/', $request)->getContent();

        self::assertSame($total, (float) ($this->reached[0]['max_duration'] ?? 0));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, float}>
     */
    public static function times(): iterable
    {
        yield 'nothing is said' => [[], [], 30.0];

        yield 'null says nothing' => [[], ['timeout' => null], 30.0];

        yield 'the request says how long it waits' => [[], ['timeout' => 70], 0.0];

        yield 'the client says how long it waits' => [['timeout' => 70], [], 0.0];

        yield 'the request says its total' => [[], ['max_duration' => 300], 300.0];

        yield 'the client says its total' => [['max_duration' => 5], [], 5.0];
    }

    #[Test]
    public function theFactoryTellsTheGuardTheTimeOfItsOptions(): void
    {
        $assemble = new ReflectionMethod(HttpClientFactory::class, 'assemble');
        $server = new LocalServer();

        if (!$server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        try {
            foreach ([[[], 30.0], [['timeout' => 70], 0.0]] as [$options, $total]) {
                $client = $assemble->invoke(null, $options + TestCertificate::trusted(), null, null, 0, new ScriptedGuard(['api.pin.invalid' => '127.0.0.1']));
                $response = $client->request('GET', $server->url('/ok', 'api.pin.invalid'));

                self::assertSame('ok', $response->getContent());
                self::assertSame($total, (float) $response->getInfo('max_duration'));
            }
        } finally {
            $server->stop();
        }
    }

    #[Test]
    public function aServerThatDripsIsLeftAtTheTotalTime(): void
    {
        $server = new LocalServer();

        if (!$server->start()) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $client = (new ReflectionMethod(HttpClientFactory::class, 'assemble'))->invoke(null, TestCertificate::trusted(), null, null, 0, new ScriptedGuard(['api.pin.invalid' => '127.0.0.1']));
        $start = microtime(true);

        try {
            $client->request('GET', $server->url('/drip', 'api.pin.invalid'), ['max_duration' => 1.0])->getContent();
            self::fail('The answer that drips must end at the limit.');
        } catch (TransportExceptionInterface) {
            self::assertLessThan(4.0, microtime(true) - $start);
        } finally {
            $server->stop();
        }
    }

    /**
     * @param array<string, mixed> $client
     * @param array<string, mixed> $request
     */
    #[Test]
    #[DataProvider('sizes')]
    public function anAnswerLargerThanTheLimitIsRefused(array $client, array $request, int $limit): void
    {
        $call = fn (int $bytes): string => $this->client($bytes)->withOptions($client)->request('GET', 'https://one.example/', $request)->getContent();

        self::assertSame($limit, \strlen($call($limit)));

        try {
            $call($limit + 1);
            self::fail('The answer must be refused.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('is larger than ' . $limit . ' bytes', $transportException->getMessage());
            self::assertStringNotContainsString('token', $transportException->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, int}>
     */
    public static function sizes(): iterable
    {
        yield 'nothing is said' => [[], [], self::TEN_MB];

        yield 'the request says its own' => [[], ['query' => ['token' => 'a'], 'extra' => ['max_bytes' => 100]], 100];

        yield 'the client says its own' => [['extra' => ['max_bytes' => 200]], [], 200];

        yield 'the request wins, and may ask for more' => [['extra' => ['max_bytes' => 200]], ['extra' => ['max_bytes' => self::TEN_MB + 10]], self::TEN_MB + 10];

        yield 'without redirects' => [[], ['max_redirects' => 0, 'extra' => ['max_bytes' => 100]], 100];
    }

    #[Test]
    public function theSizeIsOfTheAnswerThatEndsTheRedirects(): void
    {
        $responses = [
            new MockResponse(str_repeat('a', 90), ['http_code' => 302, 'redirect_url' => 'https://one.example/b']),
            new MockResponse(str_repeat('b', 90)),
        ];
        $client = new GuardedHttpClient(new MockHttpClient($responses), new ScriptedGuard(['one.example' => '93.184.216.34']));

        self::assertSame(90, \strlen($client->request('GET', 'https://one.example/a', ['extra' => ['max_bytes' => 100]])->getContent()));
    }

    #[Test]
    public function aLimitOfSizeBelowOneIsAMistake(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->client()->request('GET', 'https://one.example/', ['extra' => ['max_bytes' => 0]]);
    }

    #[Test]
    public function anAnswerThatIsTooLargeIsNotAskedAgain(): void
    {
        $client = (new ReflectionMethod(HttpClientFactory::class, 'retrying'))->invoke(null, $this->client(101), new GenericRetryStrategy(delayMs: 1), 2);

        try {
            $client->request('GET', 'https://one.example/', ['extra' => ['max_bytes' => 100]])->getContent();
            self::fail('The answer must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertCount(1, $this->reached);
        }
    }

    private function client(int $bytes = 2): HttpClientInterface
    {
        $this->reached = [];

        return new GuardedHttpClient(new MockHttpClient(function (string $method, string $url, array $options) use ($bytes): MockResponse {
            $this->reached[] = $options;

            return new MockResponse(str_split(str_repeat('a', $bytes), 64 * 1024), ['primary_ip' => '93.184.216.34']);
        }), new ScriptedGuard(['one.example' => '93.184.216.34']));
    }
}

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
use Middag\Framework\Http\Client\SingleDeliveryHttpClient;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A request that must not be repeated reaches the server once, also when the
 * server closes a connection that was kept open.
 *
 * @internal
 */
#[CoversClass(SingleDeliveryHttpClient::class)]
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(HttpClientFactory::class)]
#[RequiresPhpExtension('curl')]
final class SingleDeliveryTest extends TestCase
{
    /** @var null|resource */
    private $process;

    private string $log = '';

    private string $base = '';

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'mfw-drop-');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = substr($address, (int) strrpos($address, ':') + 1);
        $this->base = 'http://api.pin.invalid:' . $port;

        $process = proc_open([\PHP_BINARY, __DIR__ . '/Support/dropping_server.php', $port, $this->log], [], $pipes);
        self::assertIsResource($process);
        $this->process = $process;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', (int) $port, $errno, $error, 0.1);

            if (false !== $probe) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        self::fail('The server did not start.');
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }

        @unlink($this->log);
    }

    #[Test]
    #[DataProvider('requests')]
    public function itReachesTheServerOnceWhenAKeptConnectionIsClosed(string $method, string $path, bool $guarded): void
    {
        $client = $this->client($guarded);
        self::assertSame('ok', $client->request('GET', $this->base . '/ok')->getContent());

        try {
            $client->request($method, $this->base . $path, ['body' => 'a=1'])->getStatusCode();
            self::fail('The closed connection must reach the caller as a failure.');
        } catch (TransportExceptionInterface) {
            self::assertCount(1, $this->received($method . ' /drop'));
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function requests(): iterable
    {
        foreach ([true, false] as $guarded) {
            $with = $guarded ? ', guarded' : ', no guard';

            yield 'POST' . $with => ['POST', '/drop', $guarded];

            yield 'PATCH' . $with => ['PATCH', '/drop', $guarded];
        }

        yield 'POST after a redirect, guarded' => ['POST', '/redirect', true];
    }

    #[Test]
    public function aHostThatBuildsTheGuardedClientItselfHasItToo(): void
    {
        $client = new GuardedHttpClient(HttpClient::create(), new ScriptedGuard(['api.pin.invalid' => '127.0.0.1']));
        self::assertSame('ok', $client->request('GET', $this->base . '/ok')->getContent());

        try {
            $client->request('POST', $this->base . '/drop', ['body' => 'a=1'])->getStatusCode();
            self::fail('The closed connection must reach the caller as a failure.');
        } catch (TransportExceptionInterface) {
            self::assertCount(1, $this->received('POST /drop'));
        }
    }

    #[Test]
    public function aRequestThatCanBeRepeatedKeepsTheConnection(): void
    {
        $client = $this->client(true);

        self::assertSame('ok', $client->request('GET', $this->base . '/ok')->getContent());
        self::assertSame('ok', $client->request('GET', $this->base . '/ok')->getContent());

        self::assertCount(1, array_unique($this->received('GET /ok')), 'Both used one connection.');
    }

    #[Test]
    public function theCurlOptionsOfTheCallerAreKept(): void
    {
        $seen = [];
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $options['extra']['curl'] ?? null;

            return new MockResponse('ok');
        });
        $single = [\CURLOPT_FRESH_CONNECT => true];
        $client = new SingleDeliveryHttpClient($mock, ['extra' => ['curl' => [\CURLOPT_TCP_NODELAY => 1]]]);

        $client->request('POST', 'https://api.example/a');
        $client->request('POST', 'https://api.example/b', ['extra' => ['curl' => [\CURLOPT_TCP_KEEPALIVE => 1]]]);
        $client->withOptions(['extra' => ['curl' => [\CURLOPT_TCP_KEEPIDLE => 9]]])->request('POST', 'https://api.example/c');
        $client->request('GET', 'https://api.example/d');

        self::assertSame([
            $single + [\CURLOPT_TCP_NODELAY => 1],
            $single + [\CURLOPT_TCP_KEEPALIVE => 1],
            $single + [\CURLOPT_TCP_KEEPIDLE => 9],
            null,
        ], $seen);
    }

    private function client(bool $guarded): HttpClientInterface
    {
        $options = $guarded ? [] : ['resolve' => ['api.pin.invalid' => '127.0.0.1']];

        return (new ReflectionMethod(HttpClientFactory::class, 'assemble'))
            ->invoke(null, $options, null, null, 0, $guarded ? new ScriptedGuard(['api.pin.invalid' => '127.0.0.1']) : null);
    }

    /**
     * @return list<string>
     */
    private function received(string $request): array
    {
        return array_values(array_filter(file($this->log, \FILE_IGNORE_NEW_LINES) ?: [], static fn (string $line): bool => str_starts_with($line, $request . ' ')));
    }
}

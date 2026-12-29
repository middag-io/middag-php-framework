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

use InvalidArgumentException;
use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\DestinationGuardInterface;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\ProxyResolvingDestinationGuardInterface;
use Middag\Framework\Http\Client\UnknownOutcomeException;
use Middag\Framework\Tests\Http\Client\Support\ScriptedGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * FW-023: the rules of each hop that are not Symfony's or that Symfony leaves
 * to the transport. Only HTTPS leaves, on every hop; the connected address
 * of every hop is checked; a percent-encoded host is decoded before the guard,
 * the pin and the transport see it; a SOCKS proxy that resolves locally keeps
 * the pin; a proxy given as an IP literal passes the proxy policy before any
 * request.
 *
 * @internal
 */
#[CoversClass(GuardedHttpClient::class)]
#[CoversClass(DefaultDestinationGuard::class)]
final class GuardedHttpClientHopRulesTest extends TestCase
{
    private const string PUBLIC_IP = '93.184.216.34';

    /** @var list<array{string, array<string, mixed>}> */
    private array $reached = [];

    #[Test]
    #[DataProvider('downgrades')]
    public function aRedirectFromHttpsToHttpIsRefused(string $from, string $to): void
    {
        $client = $this->client([(string) parse_url($from, \PHP_URL_HOST) => $to]);

        try {
            $client->request('GET', $from)->getStatusCode();
            self::fail('The downgrade was followed.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('leaves HTTPS for HTTP', $transportException->getMessage());
            self::assertStringContainsString('"https://one.example" to "', $transportException->getMessage());
        }

        self::assertCount(1, $this->reached, 'The HTTP hop was requested.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function downgrades(): iterable
    {
        yield 'to another host' => ['https://one.example/a', 'http://two.example/b'];

        yield 'to the same host' => ['https://one.example/a', 'http://one.example/b'];

        yield 'upper-case scheme' => ['https://one.example/a', 'HTTP://two.example/b'];
    }

    /**
     * @param array<string, string> $options
     */
    #[Test]
    #[DataProvider('plainAddresses')]
    public function anAddressThatIsNotHttpsIsRefusedAndTheMessageSaysWhatToChange(string $url, array $options): void
    {
        $client = $this->client([])->withOptions($options);

        try {
            $client->request('GET', $url)->getStatusCode();
            self::fail('The HTTP address was requested.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertSame('The address "http://one.example:8080" is not HTTPS, and only HTTPS is allowed. Change it to "https://" where it is configured.', $transportException->getMessage());
        }

        self::assertSame([], $this->reached);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function plainAddresses(): iterable
    {
        yield 'the address' => ['http://user:pw@one.example:8080/a?token=s3cret', []];

        yield 'the base address' => ['a?token=s3cret', ['base_uri' => 'http://one.example:8080/']];

        yield 'upper-case scheme' => ['HTTP://one.example:8080/a', []];
    }

    #[Test]
    public function aDowngradeIsRefusedAtTheSecondHopToo(): void
    {
        $client = $this->client([
            'one.example' => 'https://two.example/b',
            'two.example' => 'http://three.example/c',
        ]);

        try {
            $client->request('GET', 'https://one.example/a')->getStatusCode();
            self::fail('The downgrade was followed.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('"https://two.example" to "http://three.example"', $transportException->getMessage());
        }

        self::assertSame(['https://one.example/a', 'https://two.example/b'], array_column($this->reached, 0));
    }

    #[Test]
    public function theRefusalNamesOnlyTheOriginsNeverThePathOrTheQuery(): void
    {
        $client = $this->client(['one.example' => 'http://user:pw@two.example/b?token=s3cret']);

        try {
            $client->request('GET', 'https://one.example/a?key=s3cret')->getStatusCode();
            self::fail('The downgrade was followed.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringNotContainsString('s3cret', $transportException->getMessage());
            self::assertStringNotContainsString('pw', $transportException->getMessage());
        }
    }

    #[Test]
    public function anHttpsHopIsFollowed(): void
    {
        $client = $this->client(['one.example' => 'https://two.example/b', 'two.example' => 'https://three.example/c']);

        self::assertSame(200, $client->request('GET', 'https://one.example/a')->getStatusCode());
        self::assertCount(3, $this->reached);
    }

    #[Test]
    #[DataProvider('writesSentElsewhere')]
    public function aWriteIsNotSentToAnotherOriginByARedirect(string $method, int $code, string $to, array $accepted = []): void
    {
        $failure = null;

        try {
            $this->client(['one.example' => $to], $code)->request($method, 'https://one.example/a?k=s3cret', ['body' => 'payload', 'extra' => ['redirect_origins' => $accepted]])->getStatusCode();
        } catch (TransportExceptionInterface $transportException) {
            $failure = $transportException;
        }

        self::assertNotNull($failure);
        self::assertCount(1, $this->reached);
        self::assertTrue(UnknownOutcomeException::isCauseOf($failure));
        self::assertStringContainsString('sends the ' . $method . ' to "' . strstr($to, '/b', true) . '"', $failure->getMessage());
        self::assertStringNotContainsString('s3cret', $failure->getMessage());
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: string, 3?: list<string>}>
     */
    public static function writesSentElsewhere(): iterable
    {
        yield 'a 307 to another host' => ['POST', 307, 'https://two.example/b?k=s3cret'];

        yield 'a 308 to another port' => ['POST', 308, 'https://one.example:8443/b'];

        yield 'a 307 to HTTP' => ['POST', 307, 'http://one.example/b'];

        yield 'a PUT keeps its method on a 302' => ['PUT', 302, 'https://two.example/b'];

        yield 'a GET with a body' => ['GET', 307, 'https://two.example/b'];

        yield 'a GET with a body, on a 302' => ['GET', 302, 'https://two.example/b'];

        yield 'an OPTIONS with a body' => ['OPTIONS', 307, 'https://two.example/b'];

        yield 'to an origin that is not one of the named' => ['POST', 307, 'https://two.example/b', ['https://three.example', 'https://two.example:8443']];

        yield 'a DELETE keeps its method on a 301' => ['DELETE', 301, 'https://two.example/b'];
    }

    #[Test]
    public function aReadingWithNoBodyFollowsToAnotherOrigin(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            self::assertSame(200, $this->client(['one.example' => 'https://two.example/b'], 307)->request($method, 'https://one.example/a')->getStatusCode(), $method);
        }
    }

    #[Test]
    #[TestWith(['https://one.example/a', 'https://one.example:443/b'])]
    #[TestWith(['https://one.example:443/a', 'https://one.example/b'])]
    #[TestWith(['https://one.example/a', 'https://One.Example/b'])]
    #[TestWith(['https://one.example/a', 'https://one.example./b'])]
    #[TestWith(['https://one.example./a', 'https://one.example/b'])]
    public function oneOriginWrittenInAnotherWayIsTheSame(string $from, string $to): void
    {
        $headers = [];
        $client = new GuardedHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers, $to): MockResponse {
            $headers[] = implode("\n", $options['headers']);

            return 1 === \count($headers) ? new MockResponse('', ['http_code' => 307, 'redirect_url' => $to]) : new MockResponse('ok');
        }), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));

        self::assertSame('ok', $client->request('POST', $from, ['body' => 'payload', 'headers' => ['X-Api-Key' => 'k']])->getContent());
        self::assertStringContainsStringIgnoringCase('x-api-key: k', $headers[1]);
    }

    #[Test]
    public function aWriteFollowsARedirectWithinItsOrigin(): void
    {
        $reached = [];
        $client = new GuardedHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$reached): MockResponse {
            $reached[] = $method . ' ' . $url . ' ' . $options['body'];

            return 1 === \count($reached) ? new MockResponse('', ['http_code' => 308, 'redirect_url' => 'https://one.example/b']) : new MockResponse('ok');
        }), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));

        self::assertSame('ok', $client->request('POST', 'https://one.example/a', ['body' => 'payload'])->getContent());
        self::assertSame(['POST https://one.example/a payload', 'POST https://one.example/b payload'], $reached);
    }

    #[Test]
    public function aWriteFollowsToAnOriginThatTheCallNamesAndTheCredentialsStay(): void
    {
        $given = ['extra' => ['redirect_origins' => ['https://Two.example:443']]];
        $request = ['body' => 'payload', 'headers' => ['Authorization' => 'Bearer s3cret', 'X-Api-Key' => 'k']];

        foreach ([fn (): ResponseInterface => $this->client(['one.example' => 'https://two.example/b'], 307)->request('POST', 'https://one.example/a', $request + $given), fn (): ResponseInterface => $this->client(['one.example' => 'https://two.example/b'], 307)->withOptions($given)->request('POST', 'https://one.example/a', $request)] as $call) {
            self::assertSame(200, $call()->getStatusCode());
            self::assertCount(2, $this->reached);
            self::assertSame('payload', $this->reached[1][1]['body']);
            $headers = implode("\n", (array) $this->reached[1][1]['headers']);
            self::assertStringNotContainsStringIgnoringCase('authorization:', $headers);
            self::assertStringNotContainsStringIgnoringCase('x-api-key', $headers);
        }
    }

    #[Test]
    public function anOriginThatIsNotOneIsRefusedBeforeAnyRequest(): void
    {
        foreach ([['two.example'], ['https://*.example'], ['https://*'], ['http://two.example'], ['https://two.example/b'], ['https://a:b@two.example'], 'https://', [7]] as $origins) {
            try {
                $this->client([])->request('POST', 'https://one.example/a', ['extra' => ['redirect_origins' => $origins]]);
                self::fail(json_encode($origins, \JSON_THROW_ON_ERROR) . ' was accepted.');
            } catch (InvalidArgumentException $invalidArgumentException) {
                self::assertStringContainsString('extra.redirect_origins', $invalidArgumentException->getMessage());
            }
        }

        self::assertSame([], $this->reached);
    }

    #[Test]
    public function aCredentialInTheAddressIsRefused(): void
    {
        $calls = [
            [fn (): ResponseInterface => $this->client([])->request('GET', 'https://robot:s3cret@one.example/a'), 0],
            [fn (): ResponseInterface => $this->client([])->withOptions(['base_uri' => 'https://robot:s3cret@one.example/'])->request('GET', 'a'), 0],
            [fn (): ResponseInterface => $this->client(['one.example' => 'https://robot:s3cret@two.example/b'])->request('GET', 'https://one.example/a'), 1],
        ];

        foreach ($calls as [$call, $arrived]) {
            try {
                $call()->getStatusCode();
                self::fail('The address was accepted.');
            } catch (TransportExceptionInterface $failure) {
                self::assertStringContainsString('has a user or a password inside', $failure->getMessage());
                self::assertStringNotContainsString('s3cret', $failure->getMessage());
            }

            self::assertCount($arrived, $this->reached);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    #[Test]
    #[DataProvider('credentials')]
    public function aCredentialGoesOnlyToTheAddressItWasGivenFor(array $options, string $kept): void
    {
        $client = $this->client(['one.example' => 'https://two.example/b', 'two.example' => 'https://one.example.test/c'])->withOptions($options);

        $client->request('GET', 'https://one.example/a', ['headers' => ['Accept-Language' => 'pt-br']])->getStatusCode();

        [$first, $second, $third] = array_map(static fn (array $request): string => json_encode($request[1], \JSON_THROW_ON_ERROR | \JSON_PARTIAL_OUTPUT_ON_ERROR), $this->reached);
        self::assertStringContainsString($kept, $first);
        self::assertStringNotContainsString($kept, $second);
        self::assertStringNotContainsString($kept, $third);
        self::assertStringContainsString('Accept-Language: pt-br', $third);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function credentials(): iterable
    {
        yield 'a key in a header of its own' => [['headers' => ['X-Api-Key' => 's3cret']], 's3cret'];

        yield 'a header with a name that says nothing' => [['headers' => ['X-Tenant' => 's3cret']], 's3cret'];

        yield 'a bearer of the client' => [['auth_bearer' => 's3cret'], 's3cret'];

        yield 'a client certificate' => [['local_cert' => 'client.pem', 'local_pk' => 'client.key'], 'client.pem'];
    }

    #[Test]
    public function theConnectedAddressOfEveryHopIsCheckedEvenWhenItRepeats(): void
    {
        $guard = new ScriptedGuard(['one.example' => self::PUBLIC_IP, 'two.example' => self::PUBLIC_IP]);
        $client = new GuardedHttpClient($this->inner(['one.example' => 'https://two.example/b'], 302, self::PUBLIC_IP), $guard);

        $client->request('GET', 'https://one.example/a')->getContent();

        self::assertSame([self::PUBLIC_IP, self::PUBLIC_IP], $guard->connected);
    }

    #[Test]
    public function aPercentEncodedHostIsCheckedPinnedAndSentDecoded(): void
    {
        $guard = new ScriptedGuard(['public.example' => self::PUBLIC_IP]);
        $client = new GuardedHttpClient($this->inner([]), $guard);

        $client->request('GET', 'https://PUBLIC.ex%61mple:8080/a%2Fb')->getStatusCode();

        self::assertSame(['public.example'], $guard->pinned);
        self::assertSame(self::PUBLIC_IP, $this->reached[0][1]['resolve']['public.example'] ?? null);
        self::assertSame('public.example', parse_url($this->reached[0][0], \PHP_URL_HOST));
        self::assertSame('8080', (string) parse_url($this->reached[0][0], \PHP_URL_PORT));
        self::assertStringContainsString('/a%2Fb', $this->reached[0][0]);
    }

    #[Test]
    public function aPercentEncodedRedirectHostIsCheckedDecoded(): void
    {
        $guard = new ScriptedGuard(['one.example' => self::PUBLIC_IP, 'localhost' => '127.0.0.1']);
        $client = new GuardedHttpClient($this->inner(['one.example' => 'https://loc%61lhost/admin']), $guard);

        $client->request('GET', 'https://one.example/')->getStatusCode();

        self::assertSame(['one.example', 'localhost'], $guard->pinned);
        self::assertSame('127.0.0.1', $this->reached[1][1]['resolve']['localhost'] ?? null);
        self::assertSame('https://localhost/admin', $this->reached[1][0]);
    }

    #[Test]
    public function aPercentEncodedHostThatDecodesToABlockedNameIsRefused(): void
    {
        $guard = new DefaultDestinationGuard(static fn (string $host): array => 'localhost' === $host ? ['127.0.0.1'] : [self::PUBLIC_IP]);
        $client = new GuardedHttpClient($this->inner([]), $guard);

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', 'https://loc%61lhost/')->getStatusCode();
        } finally {
            self::assertSame([], $this->reached);
        }
    }

    #[Test]
    #[DataProvider('invalidEncodedHosts')]
    public function aHostThatIsNotAValidNameOnceDecodedIsRefused(string $url): void
    {
        $client = new GuardedHttpClient($this->inner([]), new ScriptedGuard());

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', $url)->getStatusCode();
        } finally {
            self::assertSame([], $this->reached);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEncodedHosts(): iterable
    {
        yield 'slash' => ['https://a%2Fb.example/'];

        yield 'at sign' => ['https://a%40b.example/'];

        yield 'nul' => ['https://a%00b.example/'];

        yield 'double encoding' => ['https://a%2561.example/'];

        yield 'space' => ['https://a%20b.example/'];
    }

    #[Test]
    #[DataProvider('proxySchemes')]
    public function withAProxyTheCheckedAddressIsStillPinned(string $proxy, bool $localResolution): void
    {
        // Whatever the proxy, the pin is set: unused when the proxy resolves, and it keeps
        // the address when the transport connects directly (a no_proxy entry it reads differently).
        $client = new GuardedHttpClient($this->inner([], 302, '10.0.0.9'), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));

        $client->request('GET', 'https://public.example/', ['proxy' => $proxy])->getStatusCode();

        self::assertSame(['public.example' => self::PUBLIC_IP], $this->reached[0][1]['resolve'] ?? [], $localResolution ? 'local resolution' : 'remote resolution');
    }

    #[Test]
    #[DataProvider('proxySchemes')]
    public function aGuardThatGivesNoAddressForAProxiedHostIsAcceptedOnlyWhenTheProxyResolves(string $proxy, bool $localResolution): void
    {
        $guard = new class implements DestinationGuardInterface {
            public function pin(string $host, string $url): string
            {
                return '';
            }

            public function assertConnected(string $ip, string $url): void {}
        };
        $client = new GuardedHttpClient($this->inner([], 302, '10.0.0.9'), $guard);

        if ($localResolution) {
            $this->expectException(TransportExceptionInterface::class);
        }

        $client->request('GET', 'https://public.example/', ['proxy' => $proxy])->getStatusCode();

        self::assertSame([], $this->reached[0][1]['resolve'] ?? []);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function proxySchemes(): iterable
    {
        yield 'socks5 resolves locally' => ['socks5://10.0.0.9:1080', true];

        yield 'socks4 resolves locally' => ['socks4://10.0.0.9:1080', true];

        yield 'socks5h resolves at the proxy' => ['socks5h://10.0.0.9:1080', false];

        yield 'socks4a resolves at the proxy' => ['socks4a://10.0.0.9:1080', false];

        yield 'http resolves at the proxy' => ['http://10.0.0.9:3128', false];

        yield 'upper-case SOCKS5' => ['SOCKS5://10.0.0.9:1080', true];
    }

    #[Test]
    #[DataProvider('ambiguousNumericProxies')]
    public function anAmbiguousNumericProxyHostIsRefusedBeforeAnyRequest(string $proxy): void
    {
        $client = new GuardedHttpClient($this->inner([]), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', 'https://public.example/', ['proxy' => $proxy])->getStatusCode();
        } finally {
            self::assertSame([], $this->reached);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ambiguousNumericProxies(): iterable
    {
        yield 'decimal' => ['http://2852039166:3128'];

        yield 'octal' => ['http://0251.0376.0251.0376:3128'];

        yield 'hex' => ['http://0xa9fea9fe:3128'];

        yield 'short' => ['http://169.254:3128'];
    }

    #[Test]
    #[DataProvider('refusedProxyLiterals')]
    public function aProxyLiteralAtAnAddressNoProxyCanSitAtIsRefusedBeforeAnyRequest(string $proxy): void
    {
        $client = new GuardedHttpClient($this->inner([]), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', 'https://public.example/', ['proxy' => $proxy])->getStatusCode();
        } finally {
            self::assertSame([], $this->reached);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedProxyLiterals(): iterable
    {
        yield 'metadata' => ['http://169.254.169.254:3128'];

        yield 'link-local' => ['http://169.254.10.1:3128'];

        yield 'ipv6 link-local' => ['http://[fe80::1]:3128'];

        yield 'ipv6 metadata' => ['http://[fd00:ec2::254]:3128'];

        yield 'ipv4-mapped metadata' => ['http://[::ffff:169.254.169.254]:3128'];

        yield 'unspecified' => ['socks5://0.0.0.0:1080'];
    }

    #[Test]
    public function aPrivateOrLoopbackProxyLiteralIsAccepted(): void
    {
        foreach (['http://10.20.30.40:3128', 'http://127.0.0.1:3128', 'http://[fd12::1]:3128'] as $proxy) {
            $this->reached = [];
            $client = new GuardedHttpClient($this->inner([]), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));

            self::assertSame(200, $client->request('GET', 'https://public.example/', ['proxy' => $proxy])->getStatusCode(), $proxy);
        }
    }

    #[Test]
    public function aProxyLiteralGoesThroughResolveProxyOfTheGuard(): void
    {
        $guard = new class implements ProxyResolvingDestinationGuardInterface {
            /** @var list<string> */
            public array $proxies = [];

            public function pin(string $host, string $url): string
            {
                return '93.184.216.34';
            }

            public function assertConnected(string $ip, string $url): void {}

            public function resolveProxy(string $host): array
            {
                $this->proxies[] = $host;

                return [$host];
            }
        };
        $client = new GuardedHttpClient($this->inner([], 302, '10.0.0.9'), $guard);

        $client->request('GET', 'https://public.example/', ['proxy' => 'http://10.0.0.9:3128'])->getContent();

        self::assertContains('10.0.0.9', $guard->proxies);
        self::assertInstanceOf(DestinationGuardInterface::class, $guard);
    }

    /**
     * @param array<string, string> $redirects host => URL the request to that host is redirected to
     */
    private function client(array $redirects, int $code = 302): GuardedHttpClient
    {
        return new GuardedHttpClient($this->inner($redirects, $code), new DefaultDestinationGuard(static fn (): array => [self::PUBLIC_IP]));
    }

    /**
     * @param array<string, string> $redirects
     */
    private function inner(array $redirects, int $code = 302, ?string $primaryIp = null): MockHttpClient
    {
        $this->reached = [];

        return new MockHttpClient(function (string $method, string $url, array $options) use ($redirects, $code, $primaryIp): MockResponse {
            $this->reached[] = [$url, $options];
            $host = (string) parse_url($url, \PHP_URL_HOST);
            $info = null !== $primaryIp ? ['primary_ip' => $primaryIp] : [];

            if (isset($redirects[$host])) {
                return new MockResponse('', ['http_code' => $code, 'redirect_url' => $redirects[$host]] + $info);
            }

            return new MockResponse('ok', $info);
        });
    }
}

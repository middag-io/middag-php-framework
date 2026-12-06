<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The trusted proxies and hosts of the standalone composition (FW-025): a
 * wildcard is refused in any spelling, hosts are required without debug, a
 * second application with other values is refused through the `Request`
 * getters, and an empty current value counts as unset.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class TrustedNetworkOptionsTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    #[DataProvider('wildcards')]
    public function aProxyListThatTrustsWhoeverConnectsIsRefused(string ...$proxies): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"trustedProxies"');

        $this->create(trustedProxies: $proxies);
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function wildcards(): iterable
    {
        foreach (['*', '**', 'REMOTE_ADDR', '0.0.0.0/0', '::/0', '0.0.0.0/00', '::0/0', '0::/0', '1.2.3.4/0', '2001:db8::/0', ' 0.0.0.0/0', '::ffff:0:0/96', '::ffff:0.0.0.0/96'] as $proxy) {
            yield $proxy => [$proxy];
        }

        // Ranges that cover a family only together.
        yield 'IPv4 halves' => ['0.0.0.0/1', '128.0.0.0/1'];

        yield 'IPv4 halves among narrow ranges' => ['10.0.0.0/8', '128.0.0.0/1', '0.0.0.0/1'];

        yield 'IPv6 halves' => ['::/1', '8000::/1'];

        yield 'IPv4-mapped halves' => ['::ffff:0:0/97', '::ffff:128.0.0.0/97'];
    }

    #[Test]
    public function aNarrowRangeAndThePrivateSubnetsAreAccepted(): void
    {
        $this->create(trustedProxies: ['10.0.0.0/8', 'fd00::/8', '192.0.2.1']);
        self::assertSame(['10.0.0.0/8', 'fd00::/8', '192.0.2.1'], Request::getTrustedProxies());

        Request::setTrustedProxies([], -1);
        $this->create(trustedProxies: ['PRIVATE_SUBNETS']);
        self::assertNotSame([], Request::getTrustedProxies());
    }

    #[Test]
    public function hostsAreRequiredWithoutDebug(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"trustedHosts"');

        $this->create(debug: false);
    }

    #[Test]
    public function aSecondApplicationWithOtherProxiesIsRefused(): void
    {
        $this->create(trustedProxies: ['10.0.0.1']);
        $this->create(trustedProxies: ['10.0.0.1']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Trusted proxies');
        $this->create(trustedProxies: ['10.0.0.2']);
    }

    #[Test]
    public function aSecondApplicationWithOtherHostsIsRefused(): void
    {
        $this->create(trustedHosts: ['^a\.example\.test$']);
        $this->create(trustedHosts: ['^a\.example\.test$']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Trusted hosts');
        $this->create(trustedHosts: ['^b\.example\.test$']);
    }

    #[Test]
    public function anEmptyCurrentValueCountsAsUnset(): void
    {
        $this->create();
        $this->create(trustedProxies: ['10.0.0.1'], trustedHosts: ['^a\.example\.test$']);

        self::assertSame(['10.0.0.1'], Request::getTrustedProxies());
        self::assertSame(['{^a\.example\.test$}i'], Request::getTrustedHosts());
    }

    /**
     * @param list<string> $trustedProxies
     * @param list<string> $trustedHosts
     */
    private function create(bool $debug = true, array $trustedProxies = [], array $trustedHosts = []): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(
            projectDir: self::APP,
            debug: $debug,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedProxies: $trustedProxies,
            trustedHosts: $trustedHosts,
        );
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}

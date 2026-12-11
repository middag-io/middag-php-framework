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
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * The global rate limit of the standalone composition (FW-025, Rate limiter):
 * the policy refuses a limit below 1 and an interval that is not a positive
 * duration, and its limit and interval reach the sliding window of the app.
 *
 * @internal
 */
#[CoversClass(RateLimitPolicy::class)]
final class RateLimitPolicyTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        $this->releaseSlots();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function theDefaultsAre120RequestsPerMinute(): void
    {
        self::assertSame(['limit' => 120, 'interval' => '1 minute'], (new RateLimitPolicy())->toArray());
        self::assertSame(['limit' => 5, 'interval' => '10 seconds'], (new RateLimitPolicy(5, '10 seconds'))->toArray());
    }

    #[Test]
    public function aLimitBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one request');

        new RateLimitPolicy(0);
    }

    #[Test]
    #[DataProvider('invalidIntervals')]
    public function anIntervalThatIsNotAPositiveDurationIsRefused(string $interval): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('The rate limit interval "%s" is not a positive duration.', $interval));

        new RateLimitPolicy(10, $interval);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIntervals(): iterable
    {
        yield 'unparsable' => ['soon'];

        yield 'zero' => ['0 seconds'];

        yield 'negative' => ['-1 minute'];
    }

    #[Test]
    public function theLimitAndTheIntervalReachTheWindowOfTheApp(): void
    {
        // The two requests have to land in the same window, and the limiter
        // reads the time from `microtime()`: the interval is the budget the
        // test has to make them both. A short interval only has to be short
        // enough to tell a Retry-After apart from the long window below, so it
        // buys that budget rather than spending it.
        $short = $this->app(new RateLimitPolicy(1, '10 seconds'));
        self::assertSame(200, $short->handle(Request::create('http://localhost/'))->getStatusCode());

        $refused = $short->handle(Request::create('http://localhost/'));
        self::assertSame(429, $refused->getStatusCode(), 'the second request is over a limit of 1');
        self::assertLessThanOrEqual(11, (int) $refused->headers->get('Retry-After'), 'a ten-second window frees the client within eleven seconds');

        $long = $this->app(new RateLimitPolicy(1, '1 hour'));
        self::assertSame(200, $long->handle(Request::create('http://localhost/'))->getStatusCode());
        self::assertGreaterThan(60, (int) $long->handle(Request::create('http://localhost/'))->headers->get('Retry-After'), 'a one-hour window keeps the client waiting');
    }

    #[Test]
    public function theClientIsServedAgainOnceTheIntervalHasElapsed(): void
    {
        // As above: the interval is the budget for the two requests that have
        // to share a window, and ageing the window is what moves the clock on.
        $app = $this->app(new RateLimitPolicy(1, '10 seconds'));
        self::assertSame(200, $app->handle(Request::create('http://localhost/'))->getStatusCode());
        self::assertSame(429, $app->handle(Request::create('http://localhost/'))->getStatusCode());

        // Two intervals later, without waiting for them: the hit of the first
        // window has fully left the sliding window.
        $this->ageTheWindowOf($app, '127.0.0.1', 1, '10 seconds', 20.0);

        self::assertSame(200, $app->handle(Request::create('http://localhost/'))->getStatusCode());
    }

    private function app(RateLimitPolicy $policy): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', logger: new NullLogger(), rateLimit: $policy);
    }

    /**
     * Move the stored window of a client back by some seconds, as if they had
     * elapsed: the Symfony limiter reads the time from `microtime()`, which
     * no clock replaces, so the test ages what the limiter stored instead of
     * sleeping.
     */
    private function ageTheWindowOf(StandaloneApp $app, string $client, int $limit, string $interval, float $seconds): void
    {
        $locator = $app->container()->get(TestServiceContainerPass::ID);
        \assert($locator instanceof ContainerInterface);
        $pool = $locator->get(StandaloneBootstrap::RATE_LIMITER_POOL_ID);
        \assert($pool instanceof CacheItemPoolInterface);

        $storage = new CacheStorage($pool);
        $id = sprintf('middag_http_%d_%s-%s', $limit, substr(hash('xxh128', $interval), 0, 8), $client);
        $window = $storage->fetch($id);
        self::assertInstanceOf(SlidingWindow::class, $window, 'the limiter stored the window of the client');

        $end = new ReflectionProperty(SlidingWindow::class, 'windowEndAt');
        $end->setValue($window, (float) $end->getValue($window) - $seconds);

        $storage->save($window);
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}

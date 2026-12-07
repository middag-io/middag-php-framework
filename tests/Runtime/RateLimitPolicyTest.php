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
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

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
        $short = $this->app(new RateLimitPolicy(1, '1 second'));
        self::assertSame(200, $short->handle(Request::create('http://localhost/'))->getStatusCode());

        $refused = $short->handle(Request::create('http://localhost/'));
        self::assertSame(429, $refused->getStatusCode(), 'the second request is over a limit of 1');
        self::assertLessThanOrEqual(2, (int) $refused->headers->get('Retry-After'), 'a one-second window frees the client within two seconds');

        $long = $this->app(new RateLimitPolicy(1, '1 hour'));
        self::assertSame(200, $long->handle(Request::create('http://localhost/'))->getStatusCode());
        self::assertGreaterThan(60, (int) $long->handle(Request::create('http://localhost/'))->headers->get('Retry-After'), 'a one-hour window keeps the client waiting');
    }

    #[Test]
    public function theClientIsServedAgainOnceTheIntervalHasElapsed(): void
    {
        $app = $this->app(new RateLimitPolicy(1, '1 second'));
        self::assertSame(200, $app->handle(Request::create('http://localhost/'))->getStatusCode());
        self::assertSame(429, $app->handle(Request::create('http://localhost/'))->getStatusCode());

        // Two intervals: the hit of the first window has fully left the sliding window.
        usleep(2_100_000);

        self::assertSame(200, $app->handle(Request::create('http://localhost/'))->getStatusCode());
    }

    private function app(RateLimitPolicy $policy): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', logger: new NullLogger(), rateLimit: $policy);
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}

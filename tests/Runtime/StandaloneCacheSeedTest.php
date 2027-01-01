<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Runtime\SecurityHeaders;
use Middag\Framework\Runtime\SessionCookieOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The application cache and the rate limiter pool of the standalone
 * composition are seeded by the project directory and the environment, as
 * Symfony seeds `cache.prefix.seed`: two projects on one machine never share
 * a namespace or a directory.
 *
 * @internal
 */
#[CoversClass(StandaloneBootstrap::class)]
final class StandaloneCacheSeedTest extends TestCase
{
    #[Test]
    public function theCacheAndTheRateLimiterPoolAreSeededByTheProject(): void
    {
        $first = $this->pools('/srv/first', 'prod');
        $again = $this->pools('/srv/first', 'prod');
        $second = $this->pools('/srv/second', 'prod');
        $staging = $this->pools('/srv/first', 'dev');

        self::assertSame($first, $again, 'the same project and environment keep their namespaces');

        foreach (['app', 'rate_limiter'] as $pool) {
            self::assertNotSame($first[$pool]['namespace'], $second[$pool]['namespace'], $pool . ': two projects');
            self::assertNotSame($first[$pool]['namespace'], $staging[$pool]['namespace'], $pool . ': two environments');
            self::assertNotSame($first[$pool]['directory'], $second[$pool]['directory'], $pool . ': two projects');
            self::assertStringStartsWith('/srv/first/var/cache/prod/', $first[$pool]['directory']);
            self::assertStringStartsWith('/srv/second/var/cache/prod/', $second[$pool]['directory']);
        }

        self::assertNotSame($first['app']['namespace'], $first['rate_limiter']['namespace'], 'the two pools of a project');
    }

    /**
     * @return array<string, array{namespace: mixed, directory: mixed}>
     */
    private function pools(string $projectDir, string $environment): array
    {
        $builder = new ContainerBuilder();
        $bootstrap = new StandaloneBootstrap(
            $projectDir,
            $environment,
            false,
            false,
            false,
            new ModuleLoader([]),
            [
                StandaloneBootstrap::SESSION_LIFETIME_PARAMETER => 43_200,
                StandaloneBootstrap::PREFIX . 'cookie' => (new SessionCookieOptions())->toArray(),
                StandaloneBootstrap::PREFIX . 'security_headers' => (new SecurityHeaders())->toArray(),
                StandaloneBootstrap::PREFIX . 'rate_limit' => (new RateLimitPolicy())->toArray(),
                ComponentIdentity::PARAMETER => 'example_app',
            ],
            [],
            null,
            false,
            null,
            false,
        );

        $bootstrap->configure($builder);

        $app = $builder->getDefinition(CacheBindings::SERVICE_ID)->getArguments();
        $limiter = $builder->getDefinition(StandaloneBootstrap::RATE_LIMITER_POOL_ID)->getArguments();

        return [
            'app' => ['namespace' => $app[1], 'directory' => $app[0]],
            'rate_limiter' => ['namespace' => $limiter[0], 'directory' => $limiter[2]],
        ];
    }
}

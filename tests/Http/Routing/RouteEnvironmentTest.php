<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use Middag\Framework\Http\Routing\RouteEnvironment;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The framework environment maps to the short names #[Route(env: ...)] uses.
 *
 * @internal
 */
#[CoversClass(RouteEnvironment::class)]
final class RouteEnvironmentTest extends TestCase
{
    private false|string $originalMiddagEnv = false;

    protected function setUp(): void
    {
        $this->originalMiddagEnv = getenv('MIDDAG_ENV');
    }

    protected function tearDown(): void
    {
        if ($this->originalMiddagEnv === false) {
            putenv('MIDDAG_ENV');
        } else {
            putenv('MIDDAG_ENV=' . $this->originalMiddagEnv);
        }
    }

    #[Test]
    #[DataProvider('environments')]
    public function aFrameworkEnvironmentMapsToItsShortName(string $environment, string $expected): void
    {
        self::assertSame($expected, RouteEnvironment::fromFrameworkEnvironment($environment));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function environments(): iterable
    {
        yield 'development' => [Environment::ENV_DEVELOPMENT, 'dev'];

        yield 'testing' => [Environment::ENV_TESTING, 'test'];

        yield 'production' => [Environment::ENV_PRODUCTION, 'prod'];

        yield 'unknown falls back to prod' => ['staging', 'prod'];
    }

    #[Test]
    public function theCurrentEnvironmentIsMapped(): void
    {
        putenv('MIDDAG_ENV=development');

        self::assertSame('dev', RouteEnvironment::current());
    }
}

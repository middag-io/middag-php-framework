<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Shared\Util;

use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The host hint is a boot slot read after the constant and the variables.
 *
 * @internal
 */
#[CoversClass(Environment::class)]
final class EnvironmentHostHintTest extends TestCase
{
    private false|string $middagEnv = false;

    private false|string $appEnv = false;

    protected function setUp(): void
    {
        $this->middagEnv = getenv('MIDDAG_ENV');
        $this->appEnv = getenv('APP_ENV');
        putenv('MIDDAG_ENV');
        putenv('APP_ENV');
        Environment::reset();
    }

    protected function tearDown(): void
    {
        Environment::reset();
        putenv($this->middagEnv === false ? 'MIDDAG_ENV' : 'MIDDAG_ENV=' . $this->middagEnv);
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
    }

    #[Test]
    public function theHintReachesGetEnvironment(): void
    {
        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());

        Environment::reportHostHint('development');

        self::assertSame(Environment::ENV_DEV, Environment::getEnvironment());
        self::assertTrue(Environment::isDevelopment());
    }

    #[Test]
    public function theVariablesWinOverTheHint(): void
    {
        Environment::reportHostHint('development');
        putenv('APP_ENV=testing');

        self::assertSame(Environment::ENV_TEST, Environment::getEnvironment());

        putenv('MIDDAG_ENV=production');

        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
    }

    #[Test]
    public function resetClearsTheHint(): void
    {
        Environment::reportHostHint('dev');
        Environment::reset();

        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());

        Environment::reportHostHint('dev');
        Environment::reportHostHint(null);

        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
    }
}

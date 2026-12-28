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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Environment::class)]
final class EnvironmentTest extends TestCase
{
    private false|string $originalMiddagEnv = false;

    private false|string $originalAppEnv = false;

    protected function setUp(): void
    {
        $this->originalMiddagEnv = getenv('MIDDAG_ENV');
        $this->originalAppEnv = getenv('APP_ENV');

        putenv('MIDDAG_ENV');
        putenv('APP_ENV');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        $this->restore('MIDDAG_ENV', $this->originalMiddagEnv);
        $this->restore('APP_ENV', $this->originalAppEnv);
    }

    #[Test]
    public function defaultsToProductionWithoutAnySignal(): void
    {
        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
        self::assertTrue(Environment::isProduction());
        self::assertFalse(Environment::isDevelopment());
        self::assertFalse(Environment::isTesting());
    }

    #[Test]
    #[DataProvider('middagEnvProvider')]
    public function middagEnvVariableIsNormalised(string $value, string $expected): void
    {
        putenv('MIDDAG_ENV=' . $value);

        self::assertSame($expected, Environment::getEnvironment());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function middagEnvProvider(): iterable
    {
        yield 'dev maps to development' => ['dev', Environment::ENV_DEV];

        yield 'local maps to development' => ['local', Environment::ENV_DEV];

        yield 'debug maps to development' => ['debug', Environment::ENV_DEV];

        yield 'development maps to development' => ['development', Environment::ENV_DEV];

        yield 'test maps to testing' => ['test', Environment::ENV_TEST];

        yield 'testing maps to testing' => ['testing', Environment::ENV_TEST];

        yield 'ci maps to testing' => ['ci', Environment::ENV_TEST];

        yield 'production maps to production' => ['production', Environment::ENV_PROD];

        yield 'unknown maps to production' => ['bogus', Environment::ENV_PROD];

        yield 'padded and uppercased normalises' => ['  DEV  ', Environment::ENV_DEV];
    }

    #[Test]
    public function appEnvIsUsedWhenMiddagEnvIsAbsent(): void
    {
        putenv('APP_ENV=development');

        self::assertSame(Environment::ENV_DEV, Environment::getEnvironment());
        self::assertTrue(Environment::isDevelopment());
    }

    #[Test]
    public function theReportedHostHintIsReadWhenNoEnvVarsPresent(): void
    {
        Environment::reportHostHint('debug');

        self::assertSame(Environment::ENV_DEV, Environment::getEnvironment());
        self::assertTrue(Environment::isDevelopment());
    }

    #[Test]
    public function aSiteThatTheHostMarksAsStagingIsNotTheProduction(): void
    {
        Environment::reportHostHint('staging');

        self::assertTrue(Environment::isStaging());
        self::assertFalse(Environment::isProduction());
        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment(), 'it is built as production, so no development tool enters');
        self::assertFalse(Environment::isDevelopment());

        putenv('APP_ENV=production');
        self::assertFalse(Environment::isStaging(), 'the variable wins over the host');
        self::assertTrue(Environment::isProduction());

        putenv('APP_ENV= Staging ');
        self::assertTrue(Environment::isStaging());
    }

    #[Test]
    public function anEnvVarWinsOverTheReportedHostHint(): void
    {
        Environment::reportHostHint('debug');
        putenv('MIDDAG_ENV=production');

        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
    }

    #[Test]
    public function anEmptyHostHintFallsThroughToProduction(): void
    {
        Environment::reportHostHint('');

        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
    }

    #[Test]
    public function resetClearsTheReportedHostHint(): void
    {
        Environment::reportHostHint('debug');
        Environment::reset();

        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
    }

    #[Test]
    public function aSubclassHasNoHostEnvironmentHook(): void
    {
        self::assertFalse(method_exists(Environment::class, 'detectHostEnvironment'));
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function phpUnitConstantForcesTestingEnvironment(): void
    {
        define('PHPUNIT_TEST', true);

        self::assertSame(Environment::ENV_TEST, Environment::getEnvironment());
        self::assertTrue(Environment::isTesting());
        self::assertFalse(Environment::isProduction());
        self::assertFalse(Environment::isDevelopment());
    }

    private function restore(string $var, false|string $value): void
    {
        if ($value === false) {
            putenv($var);

            return;
        }

        putenv($var . '=' . $value);
    }
}

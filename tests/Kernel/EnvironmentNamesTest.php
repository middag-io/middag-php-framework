<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Kernel\Loader\DiscoveryConditions;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DiscoveryConditions::class)]
#[CoversClass(Environment::class)]
final class EnvironmentNamesTest extends TestCase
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
        $this->restore('MIDDAG_ENV', $this->originalMiddagEnv);
        $this->restore('APP_ENV', $this->originalAppEnv);
    }

    #[Test]
    #[DataProvider('mappingProvider')]
    public function normalizeMapsEveryKnownValue(string $value, string $expected): void
    {
        self::assertSame($expected, DiscoveryConditions::normalize($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mappingProvider(): iterable
    {
        foreach (['dev', 'development', 'local', 'debug'] as $value) {
            yield $value => [$value, 'dev'];
        }

        foreach (['test', 'testing', 'ci'] as $value) {
            yield $value => [$value, 'test'];
        }

        foreach (['prod', 'production', 'staging'] as $value) {
            yield $value => [$value, 'prod'];
        }

        yield 'uppercase and padded' => ['  DEV  ', 'dev'];
    }

    #[Test]
    #[DataProvider('unknownProvider')]
    public function normalizeReturnsNullForUnknownValues(string $value): void
    {
        self::assertNull(DiscoveryConditions::normalize($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownProvider(): iterable
    {
        yield 'misspelled' => ['prodd'];

        yield 'empty' => [''];

        yield 'other word' => ['qa'];
    }

    #[Test]
    public function environmentTreatsUnknownAsProd(): void
    {
        putenv('MIDDAG_ENV=bogus');

        self::assertSame('prod', Environment::getEnvironment());
        self::assertTrue(Environment::isProduction());
    }

    #[Test]
    public function middagEnvWinsOverAppEnv(): void
    {
        putenv('MIDDAG_ENV=dev');
        putenv('APP_ENV=prod');

        self::assertSame('dev', Environment::getEnvironment());
    }

    #[Test]
    public function appEnvIsUsedWithoutMiddagEnv(): void
    {
        putenv('APP_ENV=testing');

        self::assertSame('test', Environment::getEnvironment());
    }

    #[Test]
    public function anUnknownEnvironmentValueNeverMatchesWhen(): void
    {
        putenv('MIDDAG_ENV=bogus');

        self::assertSame('prod', Environment::getEnvironment(), 'an unknown value runs as prod');
        self::assertNull(DiscoveryConditions::normalize('bogus'), 'discovery never maps it to a name');
        self::assertNull(DiscoveryConditions::normalize('qa'));
        self::assertSame('prod', DiscoveryConditions::normalize('production'));
    }

    private function restore(string $name, false|string $value): void
    {
        putenv($value === false ? $name : $name . '=' . $value);
    }
}

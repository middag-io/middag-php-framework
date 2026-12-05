<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Shared\Util;

use Middag\Framework\Kernel\Loader\DiscoveryConditions;

/**
 * Environment detection (platform-agnostic).
 *
 * Static helper exposing `isDevelopment()` / `isProduction()` / `isTesting()`.
 * The class is not an extension point: the adapters call it directly, so a
 * subclass changes nothing. Its protected hooks are internal.
 *
 * @api
 */
class Environment
{
    /** @var string Production environment name (Symfony's `prod`) */
    public const ENV_PROD = 'prod';

    /** @var string Development environment name (Symfony's `dev`) */
    public const ENV_DEV = 'dev';

    /** @var string Test environment name (Symfony's `test`) */
    public const ENV_TEST = 'test';

    /** The raw environment hint the host adapter reported at boot, or null. */
    private static ?string $hostHint = null;

    /**
     * Records the host platform's raw environment hint (for example the
     * host's own debug or site mode name). {@see self::getEnvironment()} reads
     * it after the `PHPUNIT_TEST` constant and the `MIDDAG_ENV` / `APP_ENV`
     * variables, and maps it through the framework's names. Null clears it.
     *
     * A boot slot: the composition root writes it once, during boot.
     */
    public static function reportHostHint(?string $hint): void
    {
        self::$hostHint = $hint;
    }

    /**
     * Clears the reported host hint.
     */
    public static function reset(): void
    {
        self::$hostHint = null;
    }

    public static function isDevelopment(): bool
    {
        return static::getEnvironment() === self::ENV_DEV;
    }

    public static function isProduction(): bool
    {
        return static::getEnvironment() === self::ENV_PROD;
    }

    public static function isTesting(): bool
    {
        return static::getEnvironment() === self::ENV_TEST;
    }

    /**
     * Returns the current environment name.
     *
     * Resolution order:
     *   1. `PHPUNIT_TEST` constant defined → test.
     *   2. `MIDDAG_ENV` / `APP_ENV` environment variable → normalized.
     *   3. the hint reported through `reportHostHint()` → normalized.
     *   4. `static::detectHostEnvironment()` adapter hook → normalized.
     *   5. default: prod (unknown values count as prod).
     */
    public static function getEnvironment(): string
    {
        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return self::ENV_TEST;
        }

        foreach (['MIDDAG_ENV', 'APP_ENV'] as $var) {
            $value = getenv($var);
            if ($value !== false && $value !== '') {
                return self::normalizeEnv($value);
            }
        }

        if (self::$hostHint !== null && self::$hostHint !== '') {
            return self::normalizeEnv(self::$hostHint);
        }

        $host = static::detectHostEnvironment();
        if ($host !== null && $host !== '') {
            return self::normalizeEnv($host);
        }

        return self::ENV_PROD;
    }

    /**
     * The host platform's environment hint, or null: none by default.
     *
     * @internal
     */
    protected static function detectHostEnvironment(): ?string
    {
        return null;
    }

    /**
     * @internal
     */
    protected static function normalizeEnv(string $env): string
    {
        return DiscoveryConditions::normalize($env) ?? self::ENV_PROD;
    }
}

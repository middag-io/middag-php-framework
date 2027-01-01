<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Shared\Util;

use Middag\Framework\Kernel\Loader\DiscoveryConditions;

/**
 * Environment detection (platform-agnostic).
 *
 * Static helper exposing `isDevelopment()` / `isProduction()` / `isTesting()` /
 * `isStaging()`. A site marked as staging is built as production
 * ({@see self::getEnvironment()} is `prod`: no development tool enters) and is
 * not production ({@see self::isProduction()} is false: code that charges
 * somebody or writes to real people asks this).
 *
 * The class is not an extension point: the adapters call it directly, so a
 * subclass changes nothing. The host reports its hint through
 * {@see self::reportHostHint()}; its protected helper is internal.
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

    /**
     * Whether this is the production. A staging environment is not, although
     * it is built as one.
     */
    public static function isProduction(): bool
    {
        return static::getEnvironment() === self::ENV_PROD && !self::isStaging();
    }

    /**
     * Whether who says the environment calls it `staging`: the variable, or
     * the host when there is no variable.
     */
    public static function isStaging(): bool
    {
        return !self::isPhpunit() && DiscoveryConditions::isStaging(self::said() ?? '');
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
     *   4. default: prod (unknown values count as prod).
     *
     * It is how the application is built, so `staging` answers `prod`; ask
     * {@see self::isProduction()} whether this is the production.
     */
    public static function getEnvironment(): string
    {
        if (self::isPhpunit()) {
            return self::ENV_TEST;
        }

        $said = self::said();

        return $said === null ? self::ENV_PROD : self::normalizeEnv($said);
    }

    /**
     * @internal
     */
    protected static function normalizeEnv(string $env): string
    {
        return DiscoveryConditions::normalize($env) ?? self::ENV_PROD;
    }

    private static function isPhpunit(): bool
    {
        return defined('PHPUNIT_TEST') && PHPUNIT_TEST;
    }

    /**
     * The name of the environment as it was said, or null when nobody said it.
     */
    private static function said(): ?string
    {
        foreach (['MIDDAG_ENV', 'APP_ENV'] as $var) {
            $value = getenv($var);

            if ($value !== false && $value !== '') {
                return $value;
            }
        }

        return self::$hostHint === '' ? null : self::$hostHint;
    }
}

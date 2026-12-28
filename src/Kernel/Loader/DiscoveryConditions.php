<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Loader;

use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Shared\Util\Environment;

/**
 * The one place that maps a host or environment value to Symfony's
 * environment names (`dev`, `test`, `prod`).
 *
 * {@see Environment} treats an unknown value as `prod`. {@see ServiceDiscovery}
 * hands the normalized name to Symfony's loader, whose `#[When]`/`#[WhenNot]`
 * compare names exactly, so a misspelled `#[When]` never matches.
 *
 * @internal
 */
final class DiscoveryConditions
{
    /**
     * Maps any host or environment value to `dev`, `test` or `prod`, or to
     * null when the value is unknown (case-insensitive, trimmed).
     */
    public static function normalize(string $value): ?string
    {
        return match (strtolower(trim($value))) {
            'dev', 'development', 'local', 'debug' => Environment::ENV_DEV,
            'test', 'testing', 'ci' => Environment::ENV_TEST,
            'prod', 'production', 'staging' => Environment::ENV_PROD,
            default => null,
        };
    }

    /**
     * Whether the raw value names a staging environment: one built as
     * production (`prod`) that is not the production.
     */
    public static function isStaging(string $value): bool
    {
        return 'staging' === strtolower(trim($value));
    }
}

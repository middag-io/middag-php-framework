<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Contract;

use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\ConfigOrigin;

/**
 * Resolve configuration values with hierarchical fallback.
 *
 * Resolution order: environment variable → host config store → default.
 *
 * Keys are provider-scoped (e.g., 'paymentprovider_secretkey') and optionally
 * entity-scoped via the $entitySlug parameter (e.g., entity 'br' resolves the
 * uppercased env var and the host store key, both suffixed with the slug).
 *
 * A blank value, the empty text, is no value: the next source answers, and with
 * none the default does, so a person who clears a field gets the default back.
 * A setting where blank is an answer says so with `$allowEmpty`, and then the
 * first source that holds the key answers, blank or not.
 *
 * @api
 *
 * @see EnvConfigResolver Default OSS implementation
 */
interface ConfigResolverInterface
{
    /**
     * Resolve a config value by key with optional entity scope.
     *
     * @param string      $key        Config key (e.g., 'paymentprovider_secretkey')
     * @param null|string $entitySlug Entity scope (e.g., 'br'). null = global.
     * @param string      $default    default value if not found anywhere
     * @param bool        $allowEmpty whether a blank value is an answer for this setting
     */
    public function get(string $key, ?string $entitySlug = null, string $default = '', bool $allowEmpty = false): string;

    /**
     * Name the source whose value {@see self::get()} uses, asked with the same
     * `$allowEmpty`, and never the value itself: the answer may go to a screen
     * or to a log also when the setting is a secret.
     *
     * @param string      $key        Config key, as in `get()`
     * @param null|string $entitySlug Entity scope, as in `get()`
     * @param bool        $allowEmpty whether a blank value is an answer for this setting
     */
    public function origin(string $key, ?string $entitySlug = null, bool $allowEmpty = false): ConfigOrigin;

    /**
     * Check if a config key has a non-empty value.
     */
    public function has(string $key, ?string $entitySlug = null): bool;
}

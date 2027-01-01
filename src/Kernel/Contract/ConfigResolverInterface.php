<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Contract;

use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\ConfigOrigin;

/**
 * Resolve configuration values with hierarchical fallback.
 *
 * The closest value wins, in this order:
 *
 * 1. the value of the entity, in the environment;
 * 2. the value of the entity, in the next source (a screen, or a file);
 * 3. the general value, in the environment;
 * 4. the general value, in the next source;
 * 5. the default.
 *
 * So a general value that the server fixes is not a lock for an entity that has
 * its own. To force the value of an entity, the server fixes the one of that
 * entity.
 *
 * Keys are provider-scoped (e.g., 'paymentprovider_secretkey') and optionally
 * entity-scoped via the $entitySlug parameter (e.g., entity 'br' resolves the
 * uppercased env var and the host store key, both suffixed with the slug).
 *
 * A blank value, the empty text, is no value: the next place answers, and with
 * none the default does, so a person who clears a field gets the default back.
 * A setting where blank is an answer says so with `$allowEmpty`, and then the
 * first place that holds the key answers, blank or not.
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

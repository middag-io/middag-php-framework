<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

/**
 * The account of the system that runs the process. `get_current_user()` of PHP
 * answers who owns the script file, which is another thing.
 *
 * @internal
 */
final class SystemAccount
{
    public static function name(): string
    {
        $account = \function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;

        if (false !== $account) {
            return $account['name'];
        }

        // Windows, or PHP without the posix extension.
        foreach (['USERNAME', 'USER'] as $variable) {
            $name = getenv($variable);

            if (\is_string($name) && '' !== $name) {
                return $name;
            }
        }

        return 'unknown';
    }
}

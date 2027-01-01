<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use Composer\InstalledVersions;

/** The library works with two majors of Symfony, and the worker of each one is another. */
final class Symfony
{
    public static function isAtLeast(string $version, string $component = 'symfony/doctrine-messenger'): bool
    {
        return version_compare((string) InstalledVersions::getVersion($component), $version, '>=');
    }
}

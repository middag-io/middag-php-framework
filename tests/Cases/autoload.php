<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The autoload of the project that runs the cases: this library, or a host that installed it. A symbolic link hides
// from __DIR__ where the project is, so bootstrap.php says it to the processes that the sets start.
use Composer\Autoload\ClassLoader;

return require (static function (): string {
    $said = getenv('CASES_AUTOLOAD');

    if ($said !== false && $said !== '') {
        return $said;
    }

    foreach (class_exists(ClassLoader::class, false) ? array_keys(ClassLoader::getRegisteredLoaders()) : [] as $vendor) {
        if (is_dir("{$vendor}/middag-io/test-cases")) {
            return "{$vendor}/autoload.php";
        }
    }

    $own = dirname(__DIR__, 2) . '/vendor/autoload.php';

    return is_file($own) ? $own : dirname(__DIR__, 4) . '/autoload.php';
})();

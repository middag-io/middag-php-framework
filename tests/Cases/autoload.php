<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The autoload of this repository, or the one of a project that installed it as a dependency.
return require is_file(dirname(__DIR__, 2) . '/vendor/autoload.php') ? dirname(__DIR__, 2) . '/vendor/autoload.php' : dirname(__DIR__, 4) . '/autoload.php';

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // The comparison of what was written is off by default, and an application turns it on here.
    $project = dirname(__DIR__);
    $container->services()->set(FilesystemInterface::class, LocalFilesystem::class)
        ->arg('$root', "{$project}/var/storage")
        ->arg('$compareAfterWrite', true);
};

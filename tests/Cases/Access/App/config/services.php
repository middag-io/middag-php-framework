<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Middag\Framework\Tests\Cases\Access\App\src\Permissions;
use Middag\Framework\Tests\Cases\Access\App\src\World;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire();
    $services->set(World::class);
    $services->alias(ClockInterface::class, World::class);
    $services->set(Permissions::class);
    $services->alias(CapabilitySourceInterface::class, Permissions::class);
    $services->set(DatabaseSessionGenerationStore::class);
    $services->alias(SessionGenerationStoreInterface::class, DatabaseSessionGenerationStore::class);
};

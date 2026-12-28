<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(SessionGenerationStoreInterface::class, DatabaseSessionGenerationStore::class)
        ->autowire();
};

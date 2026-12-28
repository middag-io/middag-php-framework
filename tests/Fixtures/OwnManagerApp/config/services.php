<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Tests\Fixtures\OwnManagerApp\src\ProjectTransactionManager;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// The project binds its own transaction manager over the connection of the composition.
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(TransactionManagerInterface::class, ProjectTransactionManager::class);
    $services->alias('test.transactions', TransactionManagerInterface::class)->public();
};

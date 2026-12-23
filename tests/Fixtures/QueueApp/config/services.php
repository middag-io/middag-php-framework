<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// The composition's own connection, kept in the compiled container for the test.
return static function (ContainerConfigurator $container): void {
    $container->services()->alias('test.database', ConnectionAdapterInterface::class)->public();
};

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Tests\Cases\Cache\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Cache\App\src\CasePool;
use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    if ($container->env() !== 'test') {
        // The pool that the library gives, in files.
        return;
    }

    $container->services()
        ->set(ClockInterface::class, CaseClock::class)
        ->set('cache.app', AdapterInterface::class)->factory([CasePool::class, 'create'])->public();
};

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(SessionGenerationStoreInterface::class, DatabaseSessionGenerationStore::class)
        ->autowire()
        // The one that WrappingAuthenticator asks for.
        ->set(SessionAuthenticator::class)
        ->autowire()
        // Clock::set() moves the time of the application in a test.
        ->set(ClockInterface::class, Clock::class);
};

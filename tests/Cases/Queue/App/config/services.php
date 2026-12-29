<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Doctrine\DBAL\Connection;
use Middag\Framework\Runtime\Internal\StandaloneSecrets;
use Middag\Framework\Tests\Cases\Queue\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Queue\TransportTime;
use Middag\Framework\Tests\Cases\Symfony;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(ClockInterface::class, CaseClock::class)
        ->set(SymfonyClockInterface::class, CaseClock::class);

    if (!Symfony::isAtLeast('8.2')) {
        $container->services()->set(Connection::class)->factory([TransportTime::class, 'connection'])->args([service(StandaloneSecrets::SERVICE_ID)])->public();
    }
};

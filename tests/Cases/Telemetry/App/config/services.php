<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Logging\DebugSwitch;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Tests\Cases\Telemetry\App\src\CaseClock;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->set(ClockInterface::class, CaseClock::class);
    // The logs of the parts, as an application turns them on.
    $services->set(LoggerFactory::class)->args([
        __DIR__ . '/../logs',
        inline_service(NullActorResolver::class),
        inline_service(NullOriginResolver::class),
        '$trace' => service(LogTrace::class),
        '$debug' => service(DebugSwitch::class),
    ]);
};

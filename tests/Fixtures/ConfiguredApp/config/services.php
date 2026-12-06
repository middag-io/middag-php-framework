<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */


use Middag\Framework\Tests\Fixtures\ConfiguredApp\src\RecordingLogger;
use Middag\Framework\Tests\Fixtures\ConfiguredApp\src\RecordingTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mailer\Transport\TransportInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(LoggerInterface::class, RecordingLogger::class);
    $services->set(TransportInterface::class, RecordingTransport::class);
};

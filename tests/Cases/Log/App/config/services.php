<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Tests\Cases\Log\App\src\Line;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // The application writes to a file of its own, whose folder is a file. The library keeps the failure from who writes.
    if (Line::$broken) {
        $services->set(LoggerInterface::class, Logger::class)->args(['app', [inline_service(StreamHandler::class)->args([__FILE__ . '/app.log'])]]);
    }

    if (Line::$names !== [] || Line::$shapes !== []) {
        $services->set(SecretRedactorInterface::class, DefaultSecretRedactor::class)->args([Line::$names, Line::$shapes]);
    }
};

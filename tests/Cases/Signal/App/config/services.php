<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\SentryErrorReporter;
use Middag\Framework\Tests\Cases\Signal\App\src\Application;
use Middag\Framework\Tests\Cases\Signal\App\src\Reporter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->parameters()->set(HttpKernelFactory::TRUSTED_CALLERS_PARAMETER, Application::$trusted ? ['127.0.0.1'] : []);

    match (Application::$reports) {
        'nothing' => null,
        'nowhere' => $container->services()->set(ErrorReporterInterface::class, SentryErrorReporter::class),
        default => $container->services()->set(ErrorReporterInterface::class, Reporter::class),
    };
};

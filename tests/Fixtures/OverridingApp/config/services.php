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
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Http\HttpClientFactory;
use Middag\Framework\Tests\Fixtures\OverridingApp\src\ProjectDatabase;
use Middag\Framework\Tests\Fixtures\OverridingApp\src\ProjectUrlGenerator;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

// The project defines every replaceable default of the composition but the
// mailer and the logger, which ConfiguredApp covers.
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('cache.app', NullAdapter::class);
    $services->set(HttpClientInterface::class, TraceableHttpClient::class)
        ->args([inline_service(HttpClientInterface::class)->factory([HttpClientFactory::class, 'create'])]);
    $services->set(Connection::class, Connection::class)
        ->factory([ProjectDatabase::class, 'connection']);
    $services->set(ConnectionAdapterInterface::class, PdoConnectionAdapter::class)
        ->args([service('project.pdo')]);
    $services->set('project.pdo', PDO::class)
        ->factory([ProjectDatabase::class, 'pdo']);
    $services->set(UrlGeneratorInterface::class, ProjectUrlGenerator::class)
        ->args([service(RouteCollection::class), service(RequestContext::class)]);
};

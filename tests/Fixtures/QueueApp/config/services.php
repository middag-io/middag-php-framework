<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// The composition's own connection, transaction manager and cache, kept in the compiled container for the test.
return static function (ContainerConfigurator $container): void {
    $container->services()->alias('test.database', ConnectionAdapterInterface::class)->public();
    $container->services()->alias('test.transactions', TransactionManagerInterface::class)->public();
    $container->services()->alias('test.cache', CacheInterface::class)->public();
    $container->services()->alias('test.mailer', MailerInterface::class)->public();
    $container->services()->alias('test.http', HttpClientInterface::class)->public();
};

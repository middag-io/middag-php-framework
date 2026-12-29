<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Http\Client\OutsideTransactionHttpClient;
use Middag\Framework\Mail\Transport\OutsideTransactionTransport;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Puts the refusal of what leaves inside a transaction around the mail transport
 * and the HTTP client of the container, whoever bound them, outside every other
 * decorator. A container that binds no {@see AfterCommitQueue} knows no
 * transaction, and nothing changes in it.
 *
 * @internal
 */
final class OutsideTransactionPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(AfterCommitQueue::class)) {
            return;
        }

        foreach ([HttpClientInterface::class => OutsideTransactionHttpClient::class, TransportInterface::class => OutsideTransactionTransport::class] as $id => $class) {
            if ($container->has($id)) {
                $container->register($class, $class)
                    ->setDecoratedService($id, null, \PHP_INT_MIN)
                    ->setArguments([new Reference('.inner'), new ServiceClosureArgument(new Reference(AfterCommitQueue::class))]);
            }
        }
    }
}

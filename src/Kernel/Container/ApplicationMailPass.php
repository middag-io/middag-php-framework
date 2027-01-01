<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Middag\Framework\Mail\MailDestination;
use Middag\Framework\Mail\Transport\ApplicationTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Puts {@see ApplicationTransport} around the mail transport of the container,
 * whoever bound it, outside every decorator of the application and inside the
 * refusal of {@see OutsideTransactionPass}. Nobody who binds no
 * {@see MailDestination} is out of production.
 *
 * @internal
 */
final class ApplicationMailPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(TransportInterface::class)) {
            return;
        }

        if (!$container->has(MailDestination::class)) {
            $container->register(MailDestination::class, MailDestination::class)->setFactory([MailDestination::class, 'everyone']);
        }

        $container->register(ApplicationTransport::class, ApplicationTransport::class)
            ->setDecoratedService(TransportInterface::class, null, \PHP_INT_MIN + 1)
            ->setArguments([
                new Reference('.inner'),
                new Reference(MailDestination::class),
                new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
    }
}

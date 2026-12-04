<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus;

use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\AddBusNameStampMiddleware;
use Symfony\Component\Messenger\Middleware\AddDefaultStampsMiddleware;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

/**
 * The default middleware stack of {@see MessengerConfigurator}, assembled in
 * plain PHP for code that has no compiled container (a script, a test).
 *
 * The stack is the one FrameworkBundle builds, in Symfony's order, minus the
 * middleware that need a container service (`decode_failed_message_middleware`
 * needs the serializer locator). The compiled container never calls this
 * factory: it builds the same stack from the `messenger.middleware.*`
 * definitions.
 *
 * Without senders the `SendMessageMiddleware` is left out and every message is
 * handled inline. With senders it receives `$dispatcher`, so the send events
 * reach the shared dispatcher as they do under FrameworkBundle.
 *
 * @api
 */
final readonly class MessageBusFactory
{
    /** The bus name the plain stack stamps, the id of the default bus in a container. */
    public const string BUS_NAME = 'messenger.bus.default';

    /**
     * @param iterable<MiddlewareInterface> $middleware added between `failed_message_processing_middleware` and `send_message`, where an adapter's middleware sits in a container
     */
    public function create(
        HandlersLocatorInterface $handlers,
        ?SendersLocatorInterface $senders = null,
        ?EventDispatcherInterface $dispatcher = null,
        iterable $middleware = [],
    ): MessageBus {
        $stack = [
            new AddDefaultStampsMiddleware(),
            new AddBusNameStampMiddleware(self::BUS_NAME),
            new RejectRedeliveredMessageMiddleware(),
            new DispatchAfterCurrentBusMiddleware(),
            new FailedMessageProcessingMiddleware(),
        ];

        foreach ($middleware as $mw) {
            $stack[] = $mw;
        }

        if ($senders instanceof SendersLocatorInterface) {
            $stack[] = new SendMessageMiddleware($senders, $dispatcher);
        }

        $stack[] = new HandleMessageMiddleware($handlers);

        return new MessageBus($stack);
    }
}

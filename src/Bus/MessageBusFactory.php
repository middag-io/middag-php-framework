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

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Bus\Middleware\UserContextFrameMiddleware;
use Middag\Framework\Bus\Middleware\UserContextMiddleware;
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
 * definitions, with one difference: a `doctrine://` message whose worker stopped
 * goes to its handler again here, and counts as a failed attempt in the
 * container, which has the retries and the failure transport for it.
 *
 * Without senders the `SendMessageMiddleware` is left out and every message is
 * handled inline. With senders it receives `$dispatcher`, so the send events
 * reach the shared dispatcher as they do under FrameworkBundle.
 *
 * With senders and a `$userContext` resolver, the user-context middleware of
 * the container stack sits right before `DispatchAfterCurrentBusMiddleware`
 * and stamps the user on the sending side, and its frame half right after it
 * (FW-008). The bus has its own frame:
 * a handler of it that dispatches on another plain bus does not inherit.
 *
 * @api
 */
final readonly class MessageBusFactory
{
    /** The bus name the plain stack stamps, the id of the default bus in a container. */
    public const string BUS_NAME = 'messenger.bus.default';

    /**
     * @param iterable<MiddlewareInterface> $middleware  added between `failed_message_processing_middleware` and `send_message`, where an adapter's middleware sits in a container
     * @param ?UserContextResolverInterface $userContext who is acting; with senders, the user-context middleware stamps it on what is sent
     */
    public function create(
        HandlersLocatorInterface $handlers,
        ?SendersLocatorInterface $senders = null,
        ?EventDispatcherInterface $dispatcher = null,
        iterable $middleware = [],
        ?UserContextResolverInterface $userContext = null,
    ): MessageBus {
        $stack = [
            new AddDefaultStampsMiddleware(),
            new AddBusNameStampMiddleware(self::BUS_NAME),
            new RejectRedeliveredMessageMiddleware(),
        ];

        $frame = $userContext instanceof UserContextResolverInterface && $senders instanceof SendersLocatorInterface ? new UserContextFrame() : null;

        if ($frame instanceof UserContextFrame) {
            $stack[] = new UserContextMiddleware($userContext, $senders, $frame);
        }

        $stack[] = new DispatchAfterCurrentBusMiddleware();

        if ($frame instanceof UserContextFrame) {
            $stack[] = new UserContextFrameMiddleware($frame);
        }
        $stack[] = new FailedMessageProcessingMiddleware();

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

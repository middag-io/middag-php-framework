<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session\Fixture;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Gives the request a session the test holds, the way the framework's own
 * session listener does, for a kernel test that is about something else than
 * the session registration (no CSRF step, no storage factory).
 *
 * @internal
 */
final readonly class AttachSessionListener
{
    public function __construct(
        private SessionInterface $session,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if ($event->isMainRequest() && !$event->getRequest()->hasSession()) {
            $event->getRequest()->setSession($this->session);
        }
    }

    /**
     * Tags the synthetic service of an instance of this class as a listener
     * of `kernel.request` at the priority of the session listener.
     */
    public static function tag(ContainerBuilder $container, string $id): void
    {
        $container->getDefinition($id)->addTag('kernel.event_listener', ['event' => 'kernel.request', 'method' => '__invoke', 'priority' => 128]);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * `terminate()` is the host's to call, after it emitted the response: it
 * dispatches `kernel.terminate` with that response, and `handle()` never
 * dispatches it on its own.
 *
 * @internal
 */
#[CoversNothing]
final class KernelTerminateTest extends TestCase
{
    #[Test]
    public function terminateDispatchesTheEventWithTheEmittedResponseAndHandleDoesNot(): void
    {
        $harness = KernelHarness::create()
            ->route('ok', '/ok', static fn (): Response => new Response('emitted'))
            ->build();

        $seen = [];
        $dispatcher = $harness->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(KernelEvents::TERMINATE, static function (TerminateEvent $event) use (&$seen): void {
            $seen[] = $event->getResponse()->getContent();
        });

        $request = Request::create('/ok');
        $response = $harness->handleRequest($request);

        self::assertSame([], $seen, 'handle() does not terminate');

        $kernel = $harness->kernel();
        self::assertInstanceOf(TerminableInterface::class, $kernel);
        $kernel->terminate($request, $response);

        self::assertSame(['emitted'], $seen);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\EventListener\RefuseController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `RefuseController` is how a `kernel.controller` listener refuses: the
 * controller becomes a closure that returns the refusal, so the action's
 * arguments are never resolved, and propagation stops so no later listener runs.
 * `fail()` does the same for a failure, which is raised when the replacement
 * is called, not by the listener.
 *
 * @internal
 */
#[CoversClass(RefuseController::class)]
final class RefuseControllerTest extends TestCase
{
    #[Test]
    public function aRefusalReplacesTheControllerAndSkipsArgumentResolutionAndLaterListeners(): void
    {
        $ran = [];
        $harness = $this->harness($ran);
        $this->listen($harness, 200, static function (ControllerEvent $event) use (&$ran): void {
            $ran[] = 'refuser';
            RefuseController::apply($event, new Response('refused', Response::HTTP_FORBIDDEN));
        });
        $this->listen($harness, 100, static function () use (&$ran): void {
            $ran[] = 'later';
        });

        $response = $harness->handleRequest(Request::create('/x/5'));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('refused', $response->getContent());
        self::assertSame(['refuser'], $ran, 'no later listener, no resolver and no action ran');
    }

    #[Test]
    public function aFailureIsRaisedWhenTheReplacementIsCalled(): void
    {
        $ran = [];
        $harness = $this->harness($ran);
        $this->listen($harness, 200, static function (ControllerEvent $event): void {
            RefuseController::fail($event, new RuntimeException('refused by failing'));
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('refused by failing');

        try {
            $harness->handleRequest(Request::create('/x/5'), false);
        } finally {
            self::assertSame([], $ran);
        }
    }

    /**
     * @param list<string> $ran
     */
    private function harness(array &$ran): KernelHarness
    {
        return KernelHarness::create()
            ->route('x', '/x/{id}', static function (int $id) use (&$ran): Response {
                $ran[] = 'action';

                return new Response('action ' . $id);
            })
            ->build();
    }

    private function listen(KernelHarness $harness, int $priority, callable $listener): void
    {
        $dispatcher = $harness->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(KernelEvents::CONTROLLER, $listener, $priority);
    }
}

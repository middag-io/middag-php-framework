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

use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Http\EventListener\DebugMarkListener;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\EventListener\RequestIdListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\EventListener\UnmatchedAddressListener;
use Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The `#[AsEventListener]` declarations are what the container registers, so
 * they are pinned to the event map: event, method and priority of every
 * listener that is not Symfony's. The kernel tests above register the same
 * priorities by hand, which would not notice a drifted attribute.
 *
 * @internal
 */
final class ListenerEventMapTest extends TestCase
{
    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('map')]
    public function theDeclaredListenerMatchesTheEventMap(string $class, string $event, string $method, int $priority): void
    {
        $reflection = new ReflectionClass($class);
        $declared = [];

        foreach ($reflection->getAttributes(AsEventListener::class) as $attribute) {
            $declared[] = $attribute->newInstance();
        }

        foreach ($reflection->getMethods() as $reflected) {
            foreach ($reflected->getAttributes(AsEventListener::class) as $attribute) {
                $instance = $attribute->newInstance();
                $instance->method ??= $reflected->getName();
                $declared[] = $instance;
            }
        }

        $matches = array_filter(
            $declared,
            static fn (AsEventListener $listener): bool => $listener->event === $event && ($listener->method ?? '__invoke') === $method,
        );

        self::assertCount(1, $matches, sprintf('%s::%s must declare exactly one listener on %s.', $class, $method, $event));
        self::assertSame($priority, array_values($matches)[0]->priority);
    }

    /**
     * @return iterable<string, array{class-string, string, string, int}>
     */
    public static function map(): iterable
    {
        yield 'unmatched address' => [UnmatchedAddressListener::class, KernelEvents::EXCEPTION, '__invoke', 66];

        yield 'unwrap' => [WrappedExceptionUnwrapListener::class, KernelEvents::EXCEPTION, '__invoke', 64];

        yield 'render' => [ExceptionRenderListener::class, KernelEvents::EXCEPTION, '__invoke', -64];

        yield 'result' => [ControllerResultListener::class, KernelEvents::VIEW, '__invoke', 0];

        yield 'lifecycle' => [ControllerLifecycleListener::class, KernelEvents::CONTROLLER, '__invoke', 40];

        yield 'lifecycle restore' => [ControllerLifecycleListener::class, KernelEvents::FINISH_REQUEST, 'restore', 0];

        yield 'middleware before' => [RouteMiddlewareListener::class, KernelEvents::CONTROLLER, 'before', 64];

        yield 'middleware after' => [RouteMiddlewareListener::class, KernelEvents::RESPONSE, 'after', 64];

        yield 'inertia upgrade' => [InertiaResponseListener::class, KernelEvents::RESPONSE, 'upgradeRedirect', 20];

        yield 'inertia action' => [InertiaResponseListener::class, KernelEvents::CONTROLLER, 'keepAction', 20_000];

        yield 'inertia action runs' => [InertiaResponseListener::class, KernelEvents::CONTROLLER_ARGUMENTS, 'actionRuns', -20_000];

        yield 'inertia action failed' => [InertiaResponseListener::class, KernelEvents::EXCEPTION, 'actionFailed', 20_000];

        yield 'inertia answer' => [InertiaResponseListener::class, KernelEvents::RESPONSE, 'keepAnswer', 20_000];

        yield 'inertia accepted' => [InertiaResponseListener::class, KernelEvents::RESPONSE, 'keepAccepted', -20_000];

        yield 'inertia vary' => [InertiaResponseListener::class, KernelEvents::RESPONSE, 'addVary', -20];

        yield 'access' => [RouteAccessListener::class, KernelEvents::CONTROLLER, '__invoke', 128];

        yield 'request id' => [RequestIdListener::class, KernelEvents::REQUEST, 'begin', 1024];

        yield 'request id end' => [RequestIdListener::class, KernelEvents::TERMINATE, 'end', -2048];

        yield 'debug mark' => [DebugMarkListener::class, KernelEvents::REQUEST, '__invoke', 512];

        yield 'cors request' => [CorsListener::class, KernelEvents::REQUEST, 'onRequest', 250];

        yield 'cors response' => [CorsListener::class, KernelEvents::RESPONSE, 'onResponse', -15];
    }
}

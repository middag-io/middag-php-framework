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

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The lifecycle listener hands the request to a controller on `kernel.controller`
 * at priority 40, after the access gate (128) and the route middleware (64), and
 * the kernel never calls `handle()` or `preHandle()` itself.
 *
 * @internal
 */
#[CoversClass(ControllerLifecycleListener::class)]
final class ControllerLifecycleListenerTest extends TestCase
{
    protected function setUp(): void
    {
        LifecycleProbeController::$calls = [];
    }

    #[Test]
    public function setRequestRunsAfterTheGateAtPriority40(): void
    {
        $lifecycle = (new ReflectionMethod(ControllerLifecycleListener::class, '__invoke'))->getAttributes(AsEventListener::class)[0]->newInstance();
        $gate = (new ReflectionMethod(RouteAccessListener::class, '__invoke'))->getAttributes(AsEventListener::class)[0]->newInstance();

        self::assertSame(KernelEvents::CONTROLLER, $lifecycle->event);
        self::assertSame(40, $lifecycle->priority);
        self::assertGreaterThan($lifecycle->priority, $gate->priority, 'the gate decides before the request is handed over');

        $granted = $this->harness(true)->handleRequest(Request::create('/probe'));
        self::assertSame(200, $granted->getStatusCode());
        self::assertSame(['setRequest', 'action'], LifecycleProbeController::$calls);
    }

    #[Test]
    public function aRefusedRequestSkipsTheLifecycle(): void
    {
        $response = $this->harness(false)->handleRequest(Request::create('/probe', server: ['HTTP_ACCEPT' => 'application/json']));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], LifecycleProbeController::$calls, 'the request is not handed to a controller that was refused');
    }

    #[Test]
    public function theKernelNeverCallsHandleOrPreHandle(): void
    {
        $this->harness(true)->handleRequest(Request::create('/probe'));

        self::assertNotContains('handle', LifecycleProbeController::$calls);
        self::assertNotContains('preHandle', LifecycleProbeController::$calls);
        self::assertFalse((new ReflectionClass(ControllerLifecycleListener::class))->hasMethod('preHandle'));
    }

    private function harness(bool $loggedIn): KernelHarness
    {
        return KernelHarness::create()
            ->controller(LifecycleProbeController::class)
            ->route('probe', '/probe', [LifecycleProbeController::class, 'action'])
            ->service(AuthenticatorInterface::class, new StubAuthenticator($loggedIn))
            ->service(CapabilityCheckerInterface::class, new StubCapabilityChecker());
    }
}

/**
 * @internal
 */
#[Auth]
final class LifecycleProbeController extends AbstractController
{
    /** @var list<string> */
    public static array $calls = [];

    public function setRequest(Request $request): void
    {
        self::$calls[] = 'setRequest';
        parent::setRequest($request);
    }

    public function handle(): void
    {
        self::$calls[] = 'handle';
    }

    public function action(): JsonResponse
    {
        self::$calls[] = 'action';

        return new JsonResponse(['ok' => true]);
    }
}

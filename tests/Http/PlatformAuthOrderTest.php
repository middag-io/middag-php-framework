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

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\PlatformAuthController;
use Middag\Framework\Tests\Http\Fixture\PlatformCheckOptOut;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The platform hook, a `kernel.controller` listener below priority 64, runs for
 * every dispatched route after the generic #[Auth] flags, a public route
 * included, so a platform attribute on a public action reaches the controller.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
final class PlatformAuthOrderTest extends TestCase
{
    #[Test]
    public function platformAttributeReachesAPublicRoute(): void
    {
        $body = $this->dispatch('publicOptOut');

        $this->assertSame(['platformCheck' => false, 'publicRoute' => true], $body);
    }

    #[Test]
    public function platformAttributeReachesALoginRequiredRoute(): void
    {
        $body = $this->dispatch('protectedOptOut');

        $this->assertSame(['platformCheck' => false, 'publicRoute' => false], $body);
    }

    #[Test]
    public function platformAttributeReachesARouteWithoutAuth(): void
    {
        $body = $this->dispatch('undeclaredOptOut');

        $this->assertSame(['platformCheck' => false, 'publicRoute' => false], $body);
    }

    #[Test]
    public function publicRouteWithoutPlatformAttributeKeepsThePlatformCheck(): void
    {
        $body = $this->dispatch('publicDefault');

        $this->assertSame(['platformCheck' => true, 'publicRoute' => true], $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(string $action): array
    {
        // A logged-in user: the gate fails closed without an authenticator.
        $authenticator = new SessionAuthenticator(new ArraySession());
        $authenticator->login(42);

        $harness = KernelHarness::create()
            ->controller(PlatformAuthController::class)
            ->authenticator($authenticator)
            ->route($action, '/' . $action, [PlatformAuthController::class, $action])
            ->build(static function (ContainerBuilder $container): void {
                // The host's platform check: after the gate (priority 64 and above is reserved).
                $container->register(PlatformAuthOptOutListener::class, PlatformAuthOptOutListener::class)
                    ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'priority' => 63]);
            });

        $response = $harness->handle((new ServerRequest('GET', '/' . $action))->withHeader('Accept', 'application/json'));

        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}

/**
 * Stands for a host adapter's platform hook (a CSRF opt-out, a sesskey, a nonce).
 *
 * @internal
 */
final class PlatformAuthOptOutListener
{
    public function __invoke(ControllerEvent $event): void
    {
        $controller = $event->getController();

        if (!is_array($controller) || !$controller[0] instanceof PlatformAuthController) {
            return;
        }

        $attributes = (new ReflectionMethod($controller[0], $controller[1]))->getAttributes(PlatformCheckOptOut::class);

        if ($attributes !== []) {
            $controller[0]->relaxPlatformCheck();
        }
    }
}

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
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\CapabilityAwareController;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The access gate forwards the rich #[Auth] CapabilityRequirement list to controllers
 * that opt in via CapabilityRequirementAwareInterface, without disturbing the
 * legacy string surface for controllers that do not.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
final class CapabilityRequirementPropagationTest extends TestCase
{
    #[Test]
    public function richRequirementsReachOptInController(): void
    {
        $response = $this->dispatch(CapabilityAwareController::class, 'guarded');

        $this->assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertSame(['moodle/course:view', 'mod/quiz:attempt'], $payload['keys']);
    }

    #[Test]
    public function controllerWithoutOptInStillReachesAction(): void
    {
        // GatedController does not implement CapabilityRequirementAwareInterface;
        // the gate must skip the rich call and leave the legacy path intact.
        $response = $this->dispatch(GatedController::class, 'secret');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('secret', (string) $response->getBody());
    }

    private function dispatch(string $controllerClass, string $action): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add($action, new Route('/' . $action, ['_controller' => [$controllerClass, $action]]));

        // An authenticated session is bound: with none, the gate refuses an
        // #[Auth(login)] action with a 401 (it fails closed), so the action
        // would never run and the forwarding could not be observed.
        $authenticator = new SessionAuthenticator(new ArraySession());
        $authenticator->login(42);

        $kernel = ContainerKernel::build($routes, [$controllerClass], instances: [AuthenticatorInterface::class => $authenticator]);

        $request = (new ServerRequest('GET', '/' . $action))->withHeader('Accept', 'application/json');

        return $kernel->handle($request);
    }
}

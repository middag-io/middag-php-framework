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

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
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
 * The access gate hands the `#[Auth]` capability requirements, in declaration
 * order, to the capability checker port; the controller carries no access code.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
final class CapabilityRequirementPropagationTest extends TestCase
{
    #[Test]
    public function richRequirementsReachTheCapabilityChecker(): void
    {
        $checker = new class implements CapabilityCheckerInterface {
            /** @var list<null|string> */
            public array $asked = [];

            public function isGranted(CapabilityRequirement $requirement): bool
            {
                $this->asked[] = $requirement->key();

                return true;
            }
        };

        $response = $this->dispatch(CapabilityAwareController::class, 'guarded', $checker);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['moodle/course:view', 'mod/quiz:attempt'], $checker->asked);
    }

    #[Test]
    public function controllerWithoutRequirementsStillReachesAction(): void
    {
        $response = $this->dispatch(GatedController::class, 'secret');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('secret', (string) $response->getBody());
    }

    private function dispatch(string $controllerClass, string $action, ?CapabilityCheckerInterface $checker = null): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add($action, new Route('/' . $action, ['_controller' => [$controllerClass, $action]]));

        // An authenticated session is bound: with none, the gate refuses an
        // #[Auth(login)] action with a 401 (it fails closed), so the action
        // would never run.
        $authenticator = new SessionAuthenticator(new ArraySession());
        $authenticator->login(42);

        $instances = [AuthenticatorInterface::class => $authenticator];

        if ($checker instanceof CapabilityCheckerInterface) {
            $instances[CapabilityCheckerInterface::class] = $checker;
        }

        $kernel = ContainerKernel::build($routes, [$controllerClass], instances: $instances);

        $request = (new ServerRequest('GET', '/' . $action))->withHeader('Accept', 'application/json');

        return $kernel->handle($request);
    }
}

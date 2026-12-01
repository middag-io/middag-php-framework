<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\InterfaceGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\LeafController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\LeafUnderOptOut;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOptOutInheritingChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOptOutOverridingChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOverridingChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareChildOwn;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareInterfaceController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\StaticAuthHandler;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TraitGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\UnregisteredGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\WeakerChildController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * How the kernel finds the #[Auth] and #[Middleware] a route declares across
 * the controller's ancestry: overridden methods, traits, interfaces, several
 * levels of parents, and handlers the container does not hold.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
final class AuthResolutionTest extends TestCase
{
    #[Test]
    public function anOverriddenActionKeepsTheParentMethodAuth(): void
    {
        $auth = $this->resolveAuth(new MethodOverridingChild(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['parent:act'], $auth->capabilities);
    }

    #[Test]
    public function aClassLevelAuthDeclaredInATraitApplies(): void
    {
        $auth = $this->resolveAuth(new TraitGuardedController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertSame(['trait:cap'], $auth->capabilities);
    }

    #[Test]
    public function anAuthDeclaredOnAnInterfaceIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/interface/i');

        $this->resolveAuth(new InterfaceGuardedController(), 'act');
    }

    #[Test]
    public function middlewareIsInheritedFromTheParentClassAndMethod(): void
    {
        self::assertSame(['parent.class', 'parent.method'], $this->middlewareIds(new MiddlewareChild(), 'act'));
    }

    #[Test]
    public function middlewareDeclaredInATraitApplies(): void
    {
        self::assertSame(['trait.middleware'], $this->middlewareIds(new TraitGuardedController(), 'act'));
    }

    #[Test]
    public function threeLevelsInheritTheTopLoginAndCapabilities(): void
    {
        $auth = $this->resolveAuth(new LeafController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['grand:cap'], $auth->capabilities);
    }

    #[Test]
    public function theConcreteClassOptOutApplies(): void
    {
        // A subclass weakens the inherited protection only explicitly, on its
        // own class or on the executed method.
        $auth = $this->resolveAuth(new WeakerChildController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertFalse($auth->login);
        self::assertSame([], $auth->capabilities);
    }

    #[Test]
    public function anAncestorClassOptOutDoesNotCarryOver(): void
    {
        // Protection inherits, opt-out does not: the ancestor's login:false is
        // skipped and the grandparent's protection applies.
        $auth = $this->resolveAuth(new LeafUnderOptOut(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['grand:cap'], $auth->capabilities);
    }

    #[Test]
    public function anOverriddenParentMethodOptOutDoesNotCarryOver(): void
    {
        $auth = $this->resolveAuth(new MethodOptOutOverridingChild(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['parent:class'], $auth->capabilities);
    }

    #[Test]
    public function theExecutedParentMethodOptOutStillApplies(): void
    {
        $auth = $this->resolveAuth(new MethodOptOutInheritingChild(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertFalse($auth->login);
    }

    #[Test]
    public function middlewareAccumulatesAlongTheChain(): void
    {
        self::assertSame(
            ['parent.class', 'child.class', 'parent.method', 'child.method'],
            $this->middlewareIds(new MiddlewareChildOwn(), 'act'),
        );
    }

    #[Test]
    public function middlewareDeclaredOnAnInterfaceIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/interface/i');

        $this->middlewareIds(new MiddlewareInterfaceController(), 'act');
    }

    #[Test]
    public function aStaticHandlerThatDeclaresAuthIsNeverRunUnchecked(): void
    {
        StaticAuthHandler::$calls = 0;

        $response = $this->dispatch([StaticAuthHandler::class, 'run']);

        self::assertSame(0, StaticAuthHandler::$calls);
        self::assertSame(500, $response->getStatusCode());
    }

    #[Test]
    public function aControllerMissingFromTheContainerStillPassesTheAuthGate(): void
    {
        UnregisteredGuardedController::$calls = 0;

        $response = $this->dispatch([UnregisteredGuardedController::class, 'act']);

        self::assertSame(0, UnregisteredGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aStaticActionOfAControllerMissingFromTheContainerStillPassesTheAuthGate(): void
    {
        UnregisteredGuardedController::$calls = 0;

        $response = $this->dispatch([UnregisteredGuardedController::class, 'staticAct']);

        self::assertSame(0, UnregisteredGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    private function resolveAuth(ControllerInterface $controller, string $method): ?Auth
    {
        $kernel = $this->kernel(new RouteCollection(), null);

        // @var null|Auth $auth
        return (new ReflectionMethod($kernel, 'resolveAuth'))->invoke($kernel, $controller, $method);
    }

    /**
     * @return list<string>
     */
    private function middlewareIds(object $controller, string $method): array
    {
        $kernel = $this->kernel(new RouteCollection(), null);

        // @var list<string> $ids
        return (new ReflectionMethod($kernel, 'attributeMiddlewareIds'))->invoke($kernel, $controller, $method);
    }

    /**
     * @param array{class-string, string} $controller
     */
    private function dispatch(array $controller): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add('target', new Route('/target', ['_controller' => $controller]));

        $kernel = $this->kernel($routes, new SessionAuthenticator(new ArraySession()));

        return $kernel->handle((new ServerRequest('GET', '/target'))->withHeader('Accept', 'application/json'));
    }

    private function kernel(RouteCollection $routes, ?AuthenticatorInterface $authenticator): HttpKernel
    {
        $psr17 = new Psr17Factory();

        return new HttpKernel(
            new readonly class($authenticator) implements ContainerInterface {
                public function __construct(private ?AuthenticatorInterface $authenticator) {}

                public function get(string $id): mixed
                {
                    if ($id === AuthenticatorInterface::class && $this->authenticator instanceof AuthenticatorInterface) {
                        return $this->authenticator;
                    }

                    throw new RuntimeException('Unbound service: ' . $id);
                }

                public function has(string $id): bool
                {
                    return $id === AuthenticatorInterface::class && $this->authenticator instanceof AuthenticatorInterface;
                }
            },
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );
    }
}

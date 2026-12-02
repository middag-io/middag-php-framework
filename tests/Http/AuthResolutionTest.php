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

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\CapChildWithContext;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\CapChildWithoutCaps;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\ClassOptOutOverProtectedMethod;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\ClassOptOutOverridingProtectedMethod;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\ConcreteMethodOptOut;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\ConcreteOptOutOverInheritedClassProtection;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\FccController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\InterfaceGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\InvokableGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\InvokableGuardedHandler;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\LeafController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\LeafUnderOptOut;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MagicGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MagicGuardedHandler;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOptOutInheritingChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOptOutOverProtectedMethod;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOptOutOverridingChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MethodOverridingChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareChildOwn;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareDedupeChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\MiddlewareInterfaceController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\NestedTraitController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\OptionalCtorController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\ProtectedSubclassOfMethodOptOut;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\SameCapOtherScopeChild;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\ScopeClaimingController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\StaticAuthHandler;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TraitAliasController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TraitGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TraitMethodOverridingController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TraitOptOutUnderGuard;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TwoDefinitionsOneKeyController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\TwoHostsOneKeyController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\UnregisteredGuardedController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\UnscopedDeclarationController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\WeakerChildController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function anInheritedParentMethodOptOutIsIgnored(): void
    {
        // The executed method is the parent's: its opt-out is not declared in
        // the concrete class, so the parent class protection applies.
        $auth = $this->resolveAuth(new MethodOptOutInheritingChild(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['parent:class'], $auth->capabilities);
    }

    #[Test]
    public function aNearerAuthWithoutCapabilitiesKeepsTheAncestorCapabilities(): void
    {
        $auth = $this->resolveAuth(new CapChildWithoutCaps(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['parent:cap'], $auth->capabilities);
        self::assertSame('course', $auth->context);
        self::assertSame(5, $auth->instanceId);
    }

    #[Test]
    public function capabilitiesJoinAndTheNearestDeclaredContextWins(): void
    {
        $auth = $this->resolveAuth(new CapChildWithContext(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertEqualsCanonicalizing(['child:cap', 'parent:cap'], $auth->capabilities);
        self::assertSame('module', $auth->context);
        self::assertSame(5, $auth->instanceId);
    }

    #[Test]
    public function nestedTraitsAreAllRead(): void
    {
        $auth = $this->resolveAuth(new NestedTraitController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertEqualsCanonicalizing(['inner:cap', 'outer:cap'], $auth->capabilities);
    }

    #[Test]
    public function anOverriddenTraitMethodKeepsItsAuth(): void
    {
        $auth = $this->resolveAuth(new TraitMethodOverridingController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['trait:method'], $auth->capabilities);
    }

    #[Test]
    public function anAliasedTraitMethodKeepsItsAuth(): void
    {
        $auth = $this->resolveAuth(new TraitAliasController(), 'aliased');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertSame(['trait:aliased'], $auth->capabilities);
    }

    #[Test]
    public function anInheritedMethodOptOutDoesNotBeatTheSubclassProtection(): void
    {
        $auth = $this->resolveAuth(new ProtectedSubclassOfMethodOptOut(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertEqualsCanonicalizing(['parent:class', 'sub:cap'], $auth->capabilities);
    }

    #[Test]
    public function anOptOutInTheConcreteMethodBodyWins(): void
    {
        $auth = $this->resolveAuth(new ConcreteMethodOptOut(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertFalse($auth->login);
    }

    #[Test]
    public function aTraitOptOutIsIgnored(): void
    {
        $auth = $this->resolveAuth(new TraitOptOutUnderGuard(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['grand:cap'], $auth->capabilities);
    }

    #[Test]
    public function middlewareIsNotDuplicatedAlongTheChain(): void
    {
        self::assertSame(['parent.class', 'child.extra', 'parent.method'], $this->middlewareIds(new MiddlewareDedupeChild(), 'act'));
    }

    #[Test]
    public function anInvokableControllerPassesTheAuthGate(): void
    {
        InvokableGuardedController::$calls = 0;

        $response = $this->dispatch(new InvokableGuardedController());

        self::assertSame(0, InvokableGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function anInvokableHandlerThatDeclaresAuthIsRefused(): void
    {
        InvokableGuardedHandler::$calls = 0;

        $body = $this->dispatchDebug(new InvokableGuardedHandler());

        self::assertSame(0, InvokableGuardedHandler::$calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('declares #[Auth]', (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    public function aControllerWithAnyConstructorParameterIsNotBuiltOutsideTheContainer(): void
    {
        OptionalCtorController::$calls = 0;

        $body = $this->dispatchDebug([OptionalCtorController::class, 'act']);

        self::assertSame(0, OptionalCtorController::$calls);
        self::assertSame(RuntimeException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('register it in the container', (string) ($body['debug']['message'] ?? ''));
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
    public function aClassOptOutLosesToAProtectedInheritedAction(): void
    {
        $auth = $this->resolveAuth(new ClassOptOutOverProtectedMethod(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['parent:act'], $auth->capabilities);
    }

    #[Test]
    public function aClassOptOutLosesToTheProtectedPrototypeOfAnOverriddenAction(): void
    {
        $auth = $this->resolveAuth(new ClassOptOutOverridingProtectedMethod(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['parent:act'], $auth->capabilities);
    }

    #[Test]
    public function anOptOutOnTheConcreteActionWinsOverItsProtectedPrototype(): void
    {
        $auth = $this->resolveAuth(new MethodOptOutOverProtectedMethod(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertFalse($auth->login);
    }

    #[Test]
    public function aTraitAliasMatchesWhateverTheCase(): void
    {
        $auth = $this->resolveAuth(new TraitAliasController(), 'ALIASED');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertSame(['trait:aliased'], $auth->capabilities);
    }

    #[Test]
    public function eachRequirementKeepsTheScopeOfItsOwnDeclarationApartFromItsOptions(): void
    {
        $requirements = $this->requirementsByKey(new CapChildWithContext(), 'act');

        // The child declares a context but no instance id; the parent declares both.
        self::assertEquals(new DeclarationScope('module'), $requirements['child:cap']->declarationScope());
        self::assertEquals(new DeclarationScope('course', 5), $requirements['parent:cap']->declarationScope());

        // The scope is never written into the options.
        self::assertSame([], $requirements['child:cap']->options);
        self::assertSame([], $requirements['parent:cap']->options);
    }

    #[Test]
    public function aDeclarationWithoutContextOrInstanceIdLeavesBothNullInTheScope(): void
    {
        $requirements = $this->requirementsByKey(new UnscopedDeclarationController(), 'act');

        // The attribute defaults ('system', 0) are not a declared scope.
        self::assertEquals(new DeclarationScope(), $requirements['unscoped:cap']->declarationScope());
        self::assertSame([], $requirements['unscoped:cap']->options);
    }

    #[Test]
    public function aRequirementKeepsItsOwnOptionsApartFromTheDeclarationScope(): void
    {
        $requirements = $this->requirementsByKey(new ScopeClaimingController(), 'act');

        self::assertSame(['contextlevel' => 'user', 'instanceid' => 3], $requirements['explicit:cap']->options);
        self::assertEquals(new DeclarationScope('course', 7), $requirements['explicit:cap']->declarationScope());
    }

    #[Test]
    public function definitionObjectsWithOneKeyAndDifferentOptionsAreCheckedSeparately(): void
    {
        $auth = $this->resolveAuth(new TwoDefinitionsOneKeyController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);

        $options = [];

        foreach ($auth->requirements as $requirement) {
            self::assertSame('shared:cap', $requirement->key());
            $options[] = $requirement->definition?->capabilityOptions();
        }

        self::assertSame([['contextlevel' => 'course', 'instanceid' => 1], ['contextlevel' => 'module', 'instanceid' => 2]], $options);
    }

    #[Test]
    public function oneKeyUnderTwoHostsIsCheckedSeparately(): void
    {
        $auth = $this->resolveAuth(new TwoHostsOneKeyController(), 'act');

        self::assertInstanceOf(Auth::class, $auth);

        $hosts = [];

        foreach ($auth->requirements as $requirement) {
            $hosts[] = $requirement->reference?->host;
        }

        self::assertSame(['moodle', 'wordpress'], $hosts);
    }

    #[Test]
    public function theSameCapabilityUnderTwoScopesIsKeptOncePerScope(): void
    {
        $auth = $this->resolveAuth(new SameCapOtherScopeChild(), 'act');

        self::assertInstanceOf(Auth::class, $auth);

        $scopes = [];

        foreach ($auth->requirements as $requirement) {
            self::assertSame('parent:cap', $requirement->key());
            $scopes[] = $requirement->declarationScope();
        }

        self::assertEquals([new DeclarationScope('module', 9), new DeclarationScope('course', 5)], $scopes);
    }

    #[Test]
    public function aConcreteClassOptOutClearsInheritedClassProtectionWhenNoActionDeclarationProtects(): void
    {
        // Intended rule: the explicit exit in the concrete class body wins over
        // class-level protection from ancestors and traits when nothing on the
        // action itself protects it.
        $auth = $this->resolveAuth(new ConcreteOptOutOverInheritedClassProtection(), 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertFalse($auth->login);
    }

    #[Test]
    public function aMethodSharingFileAndLinesWithATraitMethodKeepsItsAuth(): void
    {
        // A class and a trait written on one line: the class's own method shares
        // the trait method's file and lines, and must not be taken for its copy.
        eval('namespace Middag\Framework\Tests\Http\Fixture\AuthResolution; use Middag\Framework\Http\Attribute\Auth; use Middag\Framework\Http\Controller\AbstractController; trait SameLineTrait { public function act(): void {} } final class SameLineController extends AbstractController { use SameLineTrait; #[Auth(login: true, capabilities: [\'same:line\'])] public function act(): void {} }');

        /** @var ControllerInterface $controller */
        $controller = new ('Middag\Framework\Tests\Http\Fixture\AuthResolution\SameLineController')();
        $auth = $this->resolveAuth($controller, 'act');

        self::assertInstanceOf(Auth::class, $auth);
        self::assertTrue($auth->login);
        self::assertSame(['same:line'], $auth->capabilities);
    }

    #[Test]
    public function aFirstClassCallableOfAControllerActionPassesTheAuthGate(): void
    {
        UnregisteredGuardedController::$calls = 0;

        $controller = new UnregisteredGuardedController();
        $response = $this->dispatch($controller->act(...));

        self::assertSame(0, UnregisteredGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aFirstClassCallableAnsweredByCallPassesTheAuthGate(): void
    {
        MagicGuardedController::$calls = 0;

        $controller = new MagicGuardedController();
        $response = $this->dispatch($controller->magic(...));

        self::assertSame(0, MagicGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aClosureFromCallableAnsweredByCallPassesTheAuthGate(): void
    {
        MagicGuardedController::$calls = 0;

        $response = $this->dispatch(Closure::fromCallable([new MagicGuardedController(), 'magic']));

        self::assertSame(0, MagicGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aStaticClosureAnsweredByCallStaticOfAControllerIsRefused(): void
    {
        MagicGuardedController::$calls = 0;

        $body = $this->dispatchDebug(MagicGuardedController::smagic(...));

        self::assertSame(0, MagicGuardedController::$calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aStaticClosureOfAControllerActionIsRefused(): void
    {
        UnregisteredGuardedController::$calls = 0;

        $body = $this->dispatchDebug(UnregisteredGuardedController::staticAct(...));

        self::assertSame(0, UnregisteredGuardedController::$calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aClosureOfAGuardedNonControllerAnsweredByCallIsRefused(): void
    {
        MagicGuardedHandler::$calls = 0;

        $handler = new MagicGuardedHandler();
        $body = $this->dispatchDebug($handler->magic(...));

        self::assertSame(0, MagicGuardedHandler::$calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aClosureThatDeclaresItsOwnAuthIsRefused(): void
    {
        $calls = 0;
        $handler = #[Auth(login: true)] static function () use (&$calls): array {
            ++$calls;

            return ['area' => 'closure'];
        };

        $body = $this->dispatchDebug($handler);

        self::assertSame(0, $calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('closures are not gated', (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    public function aClosureThatDeclaresItsOwnMiddlewareIsRefused(): void
    {
        $handler = #[Middleware('closure.middleware')] static fn (): array => ['area' => 'closure'];
        $body = $this->dispatchDebug($handler);

        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('closures are not gated', (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    #[DataProvider('provideGuardedFccActions')]
    public function aFirstClassCallableOfAnActionWithItsOwnAttributesPassesTheGate(string $action): void
    {
        FccController::$calls = 0;

        $controller = new FccController();
        $response = $this->dispatch($controller->{$action}(...));

        self::assertSame(0, FccController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGuardedFccActions(): iterable
    {
        yield 'method #[Auth]' => ['pubAuth'];

        yield 'method #[Auth] and #[Middleware]' => ['pubMw'];

        yield 'trait method #[Auth]' => ['traitAct'];
    }

    #[Test]
    public function aFirstClassCallableOfAnOpenActionRuns(): void
    {
        FccController::$calls = 0;

        $controller = new FccController();
        $response = $this->dispatch($controller->open(...));

        self::assertSame(1, FccController::$calls);
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function aCallAnsweredNameThatLooksAnonymousStillPassesTheGate(): void
    {
        MagicGuardedController::$calls = 0;

        $controller = new MagicGuardedController();
        $response = $this->dispatch($controller->{'{closure}'}(...));

        self::assertSame(0, MagicGuardedController::$calls);
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aCallStaticAnsweredNameThatLooksAnonymousIsRefused(): void
    {
        MagicGuardedController::$calls = 0;

        $body = $this->dispatchDebug([MagicGuardedController::class, '{closure}'](...));

        self::assertSame(0, MagicGuardedController::$calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aStaticHandlerThatDeclaresAuthIsNeverRunUnchecked(): void
    {
        StaticAuthHandler::$calls = 0;

        $body = $this->dispatchDebug([StaticAuthHandler::class, 'run']);

        self::assertSame(0, StaticAuthHandler::$calls);
        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('declares #[Auth]', (string) ($body['debug']['message'] ?? ''));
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

    /**
     * @return array<string, CapabilityRequirement>
     */
    private function requirementsByKey(ControllerInterface $controller, string $method): array
    {
        $auth = $this->resolveAuth($controller, $method);

        self::assertInstanceOf(Auth::class, $auth);

        $requirements = [];

        foreach ($auth->requirements as $requirement) {
            self::assertInstanceOf(CapabilityRequirement::class, $requirement);
            $requirements[(string) $requirement->key()] = $requirement;
        }

        return $requirements;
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
     * Dispatch with debug output on, so the JSON envelope names the exception.
     *
     * @return array<string, mixed>
     */
    private function dispatchDebug(mixed $controller): array
    {
        $previous = $_ENV['APP_DEBUG'] ?? null;
        $_ENV['APP_DEBUG'] = '1';

        try {
            $response = $this->dispatch($controller);
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $previous;
            }
        }

        self::assertSame(500, $response->getStatusCode());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    private function dispatch(mixed $controller): ResponseInterface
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

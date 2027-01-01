<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\DependencyInjection;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Tests\Http\Fixture\AccessMatrixController;
use Middag\Framework\Tests\Http\Fixture\AuthResolution\InterfaceGuardedController;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Fixture\PlainActionController;
use Middag\Framework\Tests\Http\Support\ArrayCapabilitySource;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The boot check: an action that declares access no bound port can decide
 * fails the compile, naming the class, the action and the missing port, and a
 * default that disagrees with the authenticator fails it too.
 *
 * @internal
 */
#[CoversClass(AccessConfigurationPass::class)]
final class AccessConfigurationPassTest extends TestCase
{
    #[Test]
    public function failsWithoutAnAuthenticator(): void
    {
        $container = $this->container(GatedController::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote(GatedController::class . '::secret()', '/') . '.*' . preg_quote(AuthenticatorInterface::class, '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function failsWithoutACapabilityChecker(): void
    {
        $container = $this->container(AccessMatrixController::class, authenticator: true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote(AccessMatrixController::class . '::capability()', '/') . '.*' . preg_quote(CapabilityCheckerInterface::class, '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function failsWhenTheSessionCheckerHasNoSource(): void
    {
        $container = $this->container(AccessMatrixController::class, authenticator: true);
        $container->register(CapabilityCheckerInterface::class, SessionCapabilityChecker::class)->setAutowired(true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote(AccessMatrixController::class . '::capability()', '/') . '.*' . preg_quote(CapabilitySourceInterface::class, '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aSourceNamedInTheDefinitionOfTheSessionCheckerIsEnough(): void
    {
        foreach ([['$source' => new Reference('app.source')], [1 => new Definition(ArrayCapabilitySource::class)]] as $arguments) {
            $container = $this->container(AccessMatrixController::class, authenticator: true);
            $container->register('app.source', ArrayCapabilitySource::class);
            $container->register(CapabilityCheckerInterface::class, SessionCapabilityChecker::class)->setAutowired(true)->setArguments($arguments);

            (new AccessConfigurationPass())->process($container);
        }
    }

    #[Test]
    public function withNoRouteThatNeedsACapabilityTheGateGoesWithoutTheCheckerThatHasNoSource(): void
    {
        $container = $this->container(PlainActionController::class, authenticator: true);
        $container->register(CapabilityCheckerInterface::class, SessionCapabilityChecker::class)->setAutowired(true);
        $container->setDefinition(HttpKernelFactory::ACCESS_GATE_ID, (new Definition('stdClass', ['$capabilities' => new Reference(CapabilityCheckerInterface::class)]))->addTag(AccessConfigurationPass::DERIVED_DEFAULT_TAG));

        (new AccessConfigurationPass())->process($container);

        self::assertNull($container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->getArgument('$capabilities'));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function passesWhenEveryPortIsBound(): void
    {
        $container = $this->container(AccessMatrixController::class, authenticator: true, checker: true);

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aControllerThatDeclaresNothingNeedsNoPort(): void
    {
        (new AccessConfigurationPass())->process($this->container(PlainActionController::class));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function anOptOutNeedsNoPort(): void
    {
        $container = $this->container(GatedController::class);
        $container->getDefinition(GatedController::class)->setClass(OptOutOnly::class);

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function anAccessDefaultThatDisagreesWithTheAuthenticatorFails(): void
    {
        $publicWithAuthenticator = $this->container(PlainActionController::class, authenticator: true);
        $publicWithAuthenticator->setParameter(AccessConfigurationPass::DEFAULT_PARAMETER, AccessDefault::Public);

        try {
            (new AccessConfigurationPass())->process($publicWithAuthenticator);
            self::fail('Public with an authenticator must fail the boot.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('Public', $logicException->getMessage());
        }

        $requireWithout = $this->container(PlainActionController::class);
        $requireWithout->setParameter(AccessConfigurationPass::DEFAULT_PARAMETER, 'RequireLogin');

        try {
            (new AccessConfigurationPass())->process($requireWithout);
            self::fail('RequireLogin without an authenticator must fail the boot.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('RequireLogin', $logicException->getMessage());
        }

        // A pair that agrees passes, whichever way the composition states it.
        $agrees = $this->container(PlainActionController::class, authenticator: true);
        $agrees->setParameter(AccessConfigurationPass::DEFAULT_PARAMETER, 'require_login');
        (new AccessConfigurationPass())->process($agrees);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aHandSetGateDefaultThatDisagreesFails(): void
    {
        $container = $this->container(PlainActionController::class, authenticator: true);
        $container->setDefinition(HttpKernelFactory::ACCESS_GATE_ID, new Definition('stdClass', ['$authenticator' => null, '$capabilities' => null, '$default' => AccessDefault::Public]));

        $this->expectException(LogicException::class);

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function theFactoryDerivesTheDefaultFromTheAuthenticator(): void
    {
        $with = new ContainerBuilder();
        $with->register(AuthenticatorInterface::class, StubAuthenticator::class);
        HttpKernelFactory::register($with);
        self::assertSame(AccessDefault::RequireLogin, $with->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->getArgument('$default'));

        $without = new ContainerBuilder();
        HttpKernelFactory::register($without);
        self::assertSame(AccessDefault::Public, $without->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->getArgument('$default'));
    }

    #[Test]
    public function anAuthenticatorBoundAfterTheRegistrationIsSeenByTheGateAndTheCommand(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);

        $gate = $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertSame(AccessDefault::Public, $gate->getArgument('$default'), 'nothing was bound at the registration');

        $container->register(AuthenticatorInterface::class, StubAuthenticator::class);
        $container->register(CsrfTokenVerifierInterface::class, StubCsrfVerifier::class);
        (new AccessConfigurationPass())->process($container);

        self::assertSame(AccessDefault::RequireLogin, $gate->getArgument('$default'));

        if ($container->hasDefinition(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID)) {
            self::assertTrue($container->getDefinition(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID)->getArgument('$authenticatorBound'));
        }
    }

    #[Test]
    public function theGateIsRegisteredWithNamedArgumentsSoANewOneCannotShiftTheDefault(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);

        self::assertSame(['$authenticator', '$capabilities', '$default', '$logger'], array_keys($container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->getArguments()));
    }

    #[Test]
    public function theChallengeIsAParameterReadAtTheCompileNotAtTheRegistration(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);

        self::assertSame('Session', $container->getParameter('middag.auth_challenge'));
        self::assertSame('%middag.auth_challenge%', $container->getDefinition('middag.listener.route_access')->getArgument(3));

        $container->setParameter('middag.auth_challenge', 'Bearer');
        self::assertSame('Bearer', $container->getParameterBag()->resolveValue('%middag.auth_challenge%'));
    }

    #[Test]
    public function aTaggedInvokableThatDeclaresAuthFailsTheBootWithoutAnAuthenticator(): void
    {
        $container = $this->container(InvokableGuarded::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote(InvokableGuarded::class . '::__invoke()', '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function anAuthDeclaredOnAnInterfaceFailsTheBoot(): void
    {
        $container = $this->container(InterfaceGuardedController::class, authenticator: true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/interface/i');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function failsWithoutACsrfVerifier(): void
    {
        $container = $this->container(PlainActionController::class, authenticator: true, csrf: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote(CsrfTokenVerifierInterface::class, '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function aBoundSessionAloneNeedsAVerifierToo(): void
    {
        $container = $this->container(PlainActionController::class);
        $container->setParameter(CsrfServices::SESSION_BOUND_PARAMETER, true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/a session is bound.*' . preg_quote(CsrfTokenVerifierInterface::class, '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    public function theSessionBoundArgumentOfTheGateCountsAsABoundSession(): void
    {
        $container = $this->container(PlainActionController::class);
        $container->setDefinition(HttpKernelFactory::ACCESS_GATE_ID, new Definition('stdClass', ['$sessionBound' => true]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote(CsrfTokenVerifierInterface::class, '/') . '/');

        (new AccessConfigurationPass())->process($container);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function noAuthenticatorAndNoSessionNeedsNoVerifier(): void
    {
        (new AccessConfigurationPass())->process($this->container(PlainActionController::class));
    }

    #[Test]
    public function theGateGetsTheVerifierAndTheSessionFlagFromTheCompiledContainer(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);
        $container->register(AuthenticatorInterface::class, StubAuthenticator::class);
        $container->register(CsrfTokenVerifierInterface::class, StubCsrfVerifier::class);
        $container->setParameter(CsrfServices::SESSION_BOUND_PARAMETER, true);

        (new AccessConfigurationPass())->process($container);

        $gate = $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID);
        self::assertTrue($gate->getArgument('$sessionBound'));
        self::assertInstanceOf(Reference::class, $gate->getArgument('$csrf'));
        self::assertSame(CsrfTokenVerifierInterface::class, (string) $gate->getArgument('$csrf'));
    }

    /**
     * @param class-string $controller
     */
    private function container(string $controller, bool $authenticator = false, bool $checker = false, bool $csrf = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register($controller, $controller)->addTag(ControllerLocatorPass::TAG);

        if ($authenticator) {
            $container->register(AuthenticatorInterface::class, StubAuthenticator::class);
        }

        if ($checker) {
            $container->register(CapabilityCheckerInterface::class, StubCapabilityChecker::class);
        }

        if ($authenticator && $csrf) {
            $container->register(CsrfTokenVerifierInterface::class, StubCsrfVerifier::class);
        }

        return $container;
    }
}

/**
 * @internal
 */
final class OptOutOnly
{
    #[Auth(login: false)]
    public function act(): void {}
}

/**
 * @internal
 */
#[Auth]
final class InvokableGuarded
{
    public function __invoke(): void {}
}

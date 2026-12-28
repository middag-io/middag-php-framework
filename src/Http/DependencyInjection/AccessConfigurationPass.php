<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\DependencyInjection;

use LogicException;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Middag\Framework\Http\Contract\DeclaresCapabilitiesInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Routing\AttributeRouteControllerLoader;
use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\CapabilityDeclarationCheck;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Kernel\Loader\DiscoveryConditions;
use Middag\Framework\Kernel\StartErrors;
use Middag\Framework\Shared\Util\Environment;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Throwable;

/**
 * Fails the boot when an action declares access that no bound port can decide
 * (FW-020, Configuration failures).
 *
 * It reads every service tagged `controller.service_arguments` with
 * {@see AccessRequirementReader::forAction()} for each public method, and
 * throws a `LogicException` that names the route (when its `#[Route]` can be
 * read), the class, the action and the missing port when:
 *
 * - an action declares login (`#[Auth]`) and no {@see AuthenticatorInterface}
 *   definition or alias exists;
 * - an action declares a capability requirement and no
 *   {@see CapabilityCheckerInterface} exists, or the checker is the
 *   {@see SessionCapabilityChecker} and no {@see CapabilitySourceInterface}
 *   exists;
 * - the {@see AccessDefault} disagrees with the authenticator: `Public` with
 *   one bound, or `RequireLogin` without one. The default is the
 *   `middag.access_default` parameter when the composition set it (an
 *   {@see AccessDefault} or a case name), else the value the access gate was
 *   registered with;
 * - the CSRF step applies ({@see AccessGate::csrfApplies()}: an authenticator or
 *   a session is bound) and no {@see CsrfTokenVerifierInterface} definition or
 *   alias exists.
 *
 * It also gives the gate and the console command the values only the compiled
 * container knows: the default, the CSRF verifier and whether a session is bound
 * (the gate definition's `$sessionBound` argument, or the parameter that
 * {@see CsrfServices} sets).
 *
 * In the `dev` and `test` environments it also hands what the actions require
 * to {@see CapabilityDeclarationCheck}, which stops the start when a checker
 * that knows its capabilities does not declare one of them.
 *
 * It runs in `TYPE_BEFORE_OPTIMIZATION` at priority 0: after the
 * autoconfiguration passes that tag the controllers, and before the passes that
 * remove unused definitions, so it sees definitions nothing has injected yet.
 * What it cannot see (a closure, a route added after the compile) fails closed
 * at runtime in the gate.
 *
 * @internal
 */
final class AccessConfigurationPass implements CompilerPassInterface
{
    /** The parameter with which a composition states the access default. */
    public const string DEFAULT_PARAMETER = 'middag.access_default';

    /** Marks the gate whose default the factory derived, so the pass derives it again. */
    public const string DERIVED_DEFAULT_TAG = 'middag.access_default.derived';

    /** The service id of the host session storage, set by the session registration. */
    public const string HOST_STORAGE_PARAMETER = 'middag.session.host_storage';

    private const string CONTROLLER_TAG = 'controller.service_arguments';

    public function process(ContainerBuilder $container): void
    {
        $authenticator = $container->has(AuthenticatorInterface::class);
        $checker = $container->has(CapabilityCheckerInterface::class);

        $errors = StartErrors::of($container);
        $sessionBound = $this->sessionBound($container);

        $errors->attempt(fn () => $this->checkDefault($container, $authenticator));
        $errors->attempt(fn () => $this->checkCsrfVerifier($container, $authenticator, $sessionBound));
        $this->bindDerivedValues($container, $authenticator, $sessionBound);
        $this->bindHostSession($container);

        $reader = new AccessRequirementReader();
        $required = [];
        $source = !$checker || $this->hasCapabilitySource($container);

        foreach (array_keys($container->findTaggedServiceIds(self::CONTROLLER_TAG)) as $id) {
            $definition = $container->findDefinition($id);

            if ($definition->isAbstract()) {
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);

            if (!is_string($class) || !class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($this->isNotAnAction($method)) {
                    continue;
                }

                $requirements = $reader->forAction($class, $method->getName());

                if ($requirements->login && !$authenticator) {
                    $errors->add(new LogicException($this->message($reflection, $method, 'declares #[Auth], which requires login', AuthenticatorInterface::class)));
                }

                if ([] !== $requirements->requirements && !$checker) {
                    $errors->add(new LogicException($this->message($reflection, $method, 'declares a capability requirement', CapabilityCheckerInterface::class)));
                }

                if ([] !== $requirements->requirements && !$source) {
                    $errors->add(new LogicException(sprintf(
                        'The %s declares a capability requirement, but nothing says which capabilities a person has. Bind %s in config/services.php, over the store where the application keeps them, or bind a %s of your own. A capability given to login() grants nothing.',
                        $this->actionName($reflection, $method),
                        CapabilitySourceInterface::class,
                        CapabilityCheckerInterface::class,
                    )));
                }

                // A requirement that names only a definition class has no key
                // here: the checker of the host builds the definition.
                foreach (array_unique($requirements->capabilityKeys()) as $key) {
                    $required[] = [$this->actionName($reflection, $method), $key];
                }
            }
        }

        if ([] !== $required && $checker && $this->outsideProduction($container)) {
            $this->checkDeclaredCapabilities($container, $required);
        }

        // No action needs the checker, and it cannot be built: the gate goes
        // without one, and refuses a requirement that this pass cannot see.
        if (!$source && $container->hasDefinition(HttpKernelFactory::ACCESS_GATE_ID)) {
            $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->setArgument('$capabilities', null);
        }

        $errors->settle();
    }

    /**
     * Whether the bound checker has where to read from. Only the session
     * checker of the library needs a source: the one its definition names, or
     * the one bound to the interface.
     */
    private function hasCapabilitySource(ContainerBuilder $container): bool
    {
        $definition = $container->findDefinition(CapabilityCheckerInterface::class);

        if (SessionCapabilityChecker::class !== $container->getParameterBag()->resolveValue($definition->getClass()) || null !== $definition->getFactory() || $definition->isSynthetic()) {
            return true;
        }

        $arguments = $definition->getArguments();
        $source = $arguments['$source'] ?? $arguments[1] ?? new Reference(CapabilitySourceInterface::class);

        return !$source instanceof Reference || $container->has((string) $source);
    }

    /**
     * The environment as the test-services locator reads it: the one of the
     * composition, else the one the host reported. An unknown name is production.
     */
    private function outsideProduction(ContainerBuilder $container): bool
    {
        $environment = $container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : null;
        $environment = DiscoveryConditions::normalize(is_string($environment) ? $environment : Environment::getEnvironment());

        return in_array($environment, [Environment::ENV_DEV, Environment::ENV_TEST], true);
    }

    /**
     * The checker answers only once the container is compiled, so the check
     * runs when the HTTP kernel is built. A checker whose class is known not to
     * declare capabilities is never built for it.
     *
     * @param list<array{string, string}> $required the action as the error names it, and the key
     */
    private function checkDeclaredCapabilities(ContainerBuilder $container, array $required): void
    {
        if (!$container->hasDefinition(HttpKernelFactory::KERNEL_ID) || !$this->mayDeclareCapabilities($container)) {
            return;
        }

        $container->getDefinition(HttpKernelFactory::KERNEL_ID)->setConfigurator([
            new Definition(CapabilityDeclarationCheck::class, [
                new Reference(CapabilityCheckerInterface::class),
                // A literal % in a key or a route name is not a parameter.
                $container->getParameterBag()->escapeValue($required),
            ]),
            'verify',
        ]);
    }

    /**
     * False only when the class of the checker is known and does not implement
     * the interface. A decorator is applied after this pass, so its class counts.
     */
    private function mayDeclareCapabilities(ContainerBuilder $container): bool
    {
        $candidates = [$container->findDefinition(CapabilityCheckerInterface::class)];

        foreach ($container->getDefinitions() as $definition) {
            if (CapabilityCheckerInterface::class === ($definition->getDecoratedService()[0] ?? null)) {
                $candidates[] = $definition;
            }
        }

        foreach ($candidates as $definition) {
            $class = $container->getParameterBag()->resolveValue($definition->getClass());

            if (!is_string($class) || !class_exists($class) || is_subclass_of($class, DeclaresCapabilitiesInterface::class)) {
                return true;
            }
        }

        return false;
    }

    private function checkDefault(ContainerBuilder $container, bool $authenticator): void
    {
        $default = $this->declaredDefault($container);

        if (!$default instanceof AccessDefault) {
            return;
        }

        if (AccessDefault::Public === $default && $authenticator) {
            throw new LogicException(sprintf('The access default is Public but an %s is bound, so every route without #[Auth] would stay open; use AccessDefault::RequireLogin.', AuthenticatorInterface::class));
        }

        if (AccessDefault::RequireLogin === $default && !$authenticator) {
            throw new LogicException(sprintf('The access default is RequireLogin but no %s is bound, so it cannot be enforced; bind an authenticator or use AccessDefault::Public.', AuthenticatorInterface::class));
        }
    }

    /**
     * The one condition lives in {@see AccessGate::csrfApplies()}; this only
     * asks it and names the missing port.
     */
    private function checkCsrfVerifier(ContainerBuilder $container, bool $authenticator, bool $sessionBound): void
    {
        if (AccessGate::csrfApplies($authenticator, $sessionBound) && !$container->has(CsrfTokenVerifierInterface::class)) {
            throw new LogicException(sprintf('The CSRF step applies (%s) but no %s is bound, so every unsafe request would be refused; bind one, or call the session registration, which binds the Symfony verifier.', $authenticator ? 'an authenticator is bound' : 'a session is bound', CsrfTokenVerifierInterface::class));
        }
    }

    /**
     * Whether a session is bound: the `$sessionBound` argument of the gate
     * definition, or the parameter the session registration sets.
     */
    private function sessionBound(ContainerBuilder $container): bool
    {
        if ($container->hasDefinition(HttpKernelFactory::ACCESS_GATE_ID)
            && true === ($container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->getArguments()['$sessionBound'] ?? false)) {
            return true;
        }

        return $container->hasParameter(CsrfServices::SESSION_BOUND_PARAMETER)
            && true === $container->getParameter(CsrfServices::SESSION_BOUND_PARAMETER);
    }

    private function declaredDefault(ContainerBuilder $container): ?AccessDefault
    {
        if ($container->hasParameter(self::DEFAULT_PARAMETER)) {
            $value = $container->getParameter(self::DEFAULT_PARAMETER);

            if ($value instanceof AccessDefault) {
                return $value;
            }

            if (is_string($value)) {
                foreach (AccessDefault::cases() as $case) {
                    if (0 === strcasecmp($case->name, $value) || 0 === strcasecmp(str_replace('_', '', $value), $case->name)) {
                        return $case;
                    }
                }
            }

            throw new LogicException(sprintf('The parameter "%s" must be an AccessDefault or one of its case names.', self::DEFAULT_PARAMETER));
        }

        if (!$container->hasDefinition(HttpKernelFactory::ACCESS_GATE_ID)) {
            return null;
        }

        $gate = $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID);

        // The factory derives its value and this pass derives it again, so only
        // a value that someone set by hand can disagree.
        if ($gate->hasTag(self::DERIVED_DEFAULT_TAG)) {
            return null;
        }

        $argument = $gate->getArguments()['$default'] ?? null;

        return $argument instanceof AccessDefault ? $argument : null;
    }

    /**
     * The gate and the console command are registered before every port is
     * known. Derive their values again from the container as it is when this
     * pass runs, so a port bound after the registration is seen.
     */
    private function bindDerivedValues(ContainerBuilder $container, bool $authenticator, bool $sessionBound): void
    {
        if ($container->hasDefinition(HttpKernelFactory::ACCESS_GATE_ID)) {
            $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)
                ->setArgument('$default', AccessDefault::forAuthenticator($authenticator))
                ->setArgument('$csrf', new Reference(CsrfTokenVerifierInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE))
                ->setArgument('$sessionBound', $sessionBound);
        }

        if ($container->hasDefinition(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID)) {
            $container->getDefinition(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID)
                ->setArgument('$authenticatorBound', $authenticator)
                ->setArgument('$sessionBound', $sessionBound);
        }
    }

    /**
     * Gives a verifier built on {@see AbstractCsrfTokenVerifier} the host
     * session storage, so its stateless hook can be consulted when the host has
     * no session open. Without a bound storage it gets `null`, and the hook
     * stays closed.
     */
    private function bindHostSession(ContainerBuilder $container): void
    {
        if (!$container->has(CsrfTokenVerifierInterface::class) || !$container->hasParameter(self::HOST_STORAGE_PARAMETER)) {
            return;
        }

        $storage = $container->getParameter(self::HOST_STORAGE_PARAMETER);
        $definition = $container->findDefinition(CsrfTokenVerifierInterface::class);
        $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? CsrfTokenVerifierInterface::class);

        if (!is_string($storage) || !is_string($class) || !is_subclass_of($class, AbstractCsrfTokenVerifier::class) || $definition->hasMethodCall('useHostSession')) {
            return;
        }

        $definition->addMethodCall('useHostSession', [new Reference($storage, ContainerBuilder::NULL_ON_INVALID_REFERENCE)]);
    }

    private function isNotAnAction(ReflectionMethod $method): bool
    {
        return $method->isConstructor()
            || ('__invoke' !== $method->getName() && str_starts_with($method->getName(), '__'))
            || AbstractController::class === $method->getDeclaringClass()->getName();
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function message(ReflectionClass $class, ReflectionMethod $method, string $what, string $port): string
    {
        return sprintf(
            'The %s %s, but no %s is bound; bind one, or remove the declaration.',
            $this->actionName($class, $method),
            $what,
            $port,
        );
    }

    /**
     * The action as an error names it, with its routes when they can be read.
     *
     * @param ReflectionClass<object> $class
     */
    private function actionName(ReflectionClass $class, ReflectionMethod $method): string
    {
        $routes = $this->routeNames($class, $method);

        return sprintf('%saction %s::%s()', [] === $routes ? '' : sprintf('route "%s", ', implode('", "', $routes)), $class->getName(), $method->getName());
    }

    /**
     * The names of the routes that point at the action, read the way the route
     * loader reads `#[Route]`; an empty list when they cannot be read.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private function routeNames(ReflectionClass $class, ReflectionMethod $method): array
    {
        if ($class->isAbstract()) {
            return [];
        }

        try {
            $names = [];

            foreach ((new AttributeRouteControllerLoader())->load($class->getName())->all() as $name => $route) {
                if ([$class->getName(), $method->getName()] === $route->getDefault('_controller')) {
                    $names[] = $name;
                }
            }

            return $names;
        } catch (Throwable) {
            return [];
        }
    }
}

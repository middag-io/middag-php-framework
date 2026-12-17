<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\Framework\Http\Routing\ActionPath;
use Middag\Framework\Http\Routing\ControllerReflection;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;

/**
 * The only code that reads `#[Auth]` (FW-020, The requirement reader).
 *
 * The declarations come from the whole path of the action: the executed method
 * and its prototypes (the same method on each ancestor and in each trait,
 * aliases included), the concrete class, its ancestors, and the traits of all
 * of them, nested traits included.
 *
 * - **Opt-out.** `#[Auth(login: false)]` counts only in the body of the
 *   concrete class: on a method that class itself declares it wins outright;
 *   on the class it wins only when no declaration of the action protects it.
 *   An opt-out on an ancestor, in a trait or on an inherited method is ignored.
 * - **Join.** Declarations are joined, never overridden: login is required if
 *   any declaration requires it, and the capability requirements are the union
 *   of all of them, each with the scope of the declaration that brought it.
 * - A target that carries an opt-out and a protecting declaration (two
 *   `#[Auth]` on the method, the class or the closure, one `login: false`) is
 *   refused with a `LogicException`: the protection would be dropped silently.
 * - `#[Auth]` on an interface is refused with a `LogicException`.
 *
 * Any callable the route resolves is read. A callable of a controller action is
 * read as that action, a static one through the class it was called on; an
 * anonymous closure, or a function, is read from its own attributes only. No
 * handler needs an interface to be gated.
 *
 * @api
 */
final readonly class AccessRequirementReader
{
    private ActionPath $path;

    private string $defaultCsrfId;

    /**
     * @param null|HostComponentContextInterface $component     the host component, whose name is the default CSRF token id
     * @param null|string                        $applicationId the application id of the standalone composition, used without a host component
     * @param null|LoggerInterface               $logger        warned once per process when neither is known and the default id is {@see Csrf::DEFAULT_ID}; the container wiring passes one, a reader built by hand (a compile check) passes none and warns nothing
     */
    public function __construct(
        ?HostComponentContextInterface $component = null,
        ?string $applicationId = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->path = new ActionPath();
        $id = ComponentIdentity::resolve($component, $applicationId);

        if (null === $id && $logger instanceof LoggerInterface) {
            ComponentIdentity::warnFallbackOnce($logger, Csrf::DEFAULT_ID);
        }

        $this->defaultCsrfId = $id ?? Csrf::DEFAULT_ID;
    }

    /**
     * The token id of a route whose `#[Csrf]` gives none: the component's id,
     * or {@see Csrf::DEFAULT_ID} when the container knows no identity.
     */
    public function defaultCsrfTokenId(): string
    {
        return $this->defaultCsrfId;
    }

    /**
     * @throws LogicException when an implemented interface declares #[Auth], or a target mixes an opt-out with a protecting declaration
     */
    public function forCallable(mixed $controller, ?ReflectionFunctionAbstract $reflector = null): AccessRequirements
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            [$class, $method] = explode('::', $controller, 2);

            return $this->forAction($class, $method);
        }

        if (is_array($controller) && 2 === count($controller) && (is_object($controller[0]) || is_string($controller[0])) && is_string($controller[1])) {
            return $this->forAction($controller[0], $controller[1]);
        }

        if ($controller instanceof Closure) {
            $function = $reflector instanceof ReflectionFunction ? $reflector : new ReflectionFunction($controller);
            $action = $this->closureAction($function);

            return null === $action
                ? $this->fromAttributes($function->getAttributes(Auth::class), 'closure')->withCsrf(...$this->functionCsrf($function))
                : $this->forAction($action[0], $action[1]);
        }

        if (is_object($controller) && method_exists($controller, '__invoke')) {
            return $this->forAction($controller, '__invoke');
        }

        if (is_string($controller) && function_exists($controller)) {
            $function = new ReflectionFunction($controller);

            return $this->fromAttributes($function->getAttributes(Auth::class), sprintf('function %s()', $controller))->withCsrf(...$this->functionCsrf($function));
        }

        throw new LogicException(sprintf('The access of a %s handler cannot be read; route a controller action, an invokable or a closure.', get_debug_type($controller)));
    }

    /**
     * @throws LogicException when an implemented interface declares #[Auth], or a target mixes an opt-out with a protecting declaration
     */
    public function forAction(object|string $controller, string $method): AccessRequirements
    {
        return $this->accessForAction($controller, $method)->withCsrf(...$this->actionCsrf($controller, $method));
    }

    private function accessForAction(object|string $controller, string $method): AccessRequirements
    {
        $this->path->refuseInterfaceAttribute($controller, $method, Auth::class);

        $class = ControllerReflection::of($controller);
        $methods = $this->path->methodPrototypes($class, $method);
        $methodProtects = false;

        // Every target is checked first, so no opt-out returns before a
        // contradiction further up the path is seen.
        foreach ([...$methods, ...$this->path->classLineage($class)] as $declaration) {
            $this->refuseMixedTarget($declaration->getAttributes(Auth::class), $this->describe($declaration));
        }

        foreach ($methods as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                $auth = $attribute->newInstance();

                if (!$auth->login && $this->path->declaredInBody($declaration, $class)) {
                    return AccessRequirements::optOut($this->defaultCsrfId);
                }

                $methodProtects = $methodProtects || $auth->login;
            }
        }

        if (!$methodProtects) {
            foreach ($class->getAttributes(Auth::class) as $attribute) {
                if (!$attribute->newInstance()->login) {
                    return AccessRequirements::optOut($this->defaultCsrfId);
                }
            }
        }

        $protecting = [];

        foreach ([...$methods, ...$this->path->classLineage($class)] as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                if ($attribute->newInstance()->login) {
                    $protecting[] = $attribute;
                }
            }
        }

        return [] === $protecting ? AccessRequirements::undeclared($this->defaultCsrfId) : $this->join($protecting);
    }

    /**
     * The declarations of a closure or a function, which is its own body: an
     * opt-out on it wins outright.
     *
     * @param list<ReflectionAttribute<Auth>> $attributes
     */
    private function fromAttributes(array $attributes, string $target): AccessRequirements
    {
        $this->refuseMixedTarget($attributes, $target);

        $protecting = [];

        foreach ($attributes as $attribute) {
            if (!$attribute->newInstance()->login) {
                return AccessRequirements::optOut($this->defaultCsrfId);
            }

            $protecting[] = $attribute;
        }

        return [] === $protecting ? AccessRequirements::undeclared($this->defaultCsrfId) : $this->join($protecting);
    }

    /**
     * One target that opts out and also protects is a contradiction, and the
     * opt-out would win silently: refuse it.
     *
     * @param list<ReflectionAttribute<Auth>> $attributes the #[Auth] of one target
     */
    private function refuseMixedTarget(array $attributes, string $target): void
    {
        $optsOut = false;
        $protects = false;

        foreach ($attributes as $attribute) {
            if ($attribute->newInstance()->login) {
                $protects = true;
            } else {
                $optsOut = true;
            }
        }

        if ($optsOut && $protects) {
            throw new LogicException(sprintf('%s declares #[Auth(login: false)] next to an #[Auth] that protects it; declare one or the other.', $target));
        }
    }

    /**
     * @param ReflectionClass<object>|ReflectionMethod $declaration
     */
    private function describe(ReflectionClass|ReflectionMethod $declaration): string
    {
        return $declaration instanceof ReflectionMethod
            ? sprintf('%s::%s()', $declaration->getDeclaringClass()->getName(), $declaration->getName())
            : $declaration->getName();
    }

    /**
     * @param non-empty-list<ReflectionAttribute<Auth>> $attributes nearest first
     */
    private function join(array $attributes): AccessRequirements
    {
        $requirements = [];

        foreach ($attributes as $attribute) {
            $auth = $attribute->newInstance();
            $arguments = $attribute->getArguments();

            // Each requirement carries the scope of the declaration that
            // brought it; the attribute defaults are not a declared scope.
            $scope = new DeclarationScope(
                array_key_exists('context', $arguments) || array_key_exists(2, $arguments) ? $auth->context : null,
                array_key_exists('instanceId', $arguments) || array_key_exists(3, $arguments) ? $auth->instanceId : null,
            );

            foreach ($auth->requirements as $requirement) {
                $scoped = $requirement->withDeclarationScope($scope);
                $requirements[$this->identity($scoped)] ??= $scoped;
            }
        }

        return new AccessRequirements(true, array_values($requirements), AccessSource::Declared, false, $this->defaultCsrfId);
    }

    private function identity(CapabilityRequirement $requirement): string
    {
        $definition = $requirement->definition;

        return serialize([
            $requirement->key(),
            $requirement->reference?->host,
            $requirement->definitionClass ?? ($definition instanceof CapabilityDefinitionInterface ? $definition::class : null),
            $definition?->capabilityOptions(),
            $requirement->options,
            $requirement->declarationScope(),
        ]);
    }

    /**
     * The `#[Csrf]` of an action: the token id is read class first, method
     * last, and the method wins (nearest declaration first on each level). The
     * opt-out follows the path rule of `#[Auth(login: false)]`: it counts only
     * on the concrete class or on a method that class itself declares.
     *
     * @return array{0: bool, 1: string}
     */
    private function actionCsrf(object|string $controller, string $method): array
    {
        $this->path->refuseInterfaceAttribute($controller, $method, Csrf::class);

        $class = ControllerReflection::of($controller);
        $methods = $this->path->methodPrototypes($class, $method);
        $id = null;
        $exempt = false;

        foreach ($methods as $declaration) {
            foreach ($declaration->getAttributes(Csrf::class) as $attribute) {
                $csrf = $attribute->newInstance();
                $id ??= $csrf->id;
                $exempt = $exempt || ($csrf->disabled && $this->path->declaredInBody($declaration, $class));
            }
        }

        foreach ($this->path->classLineage($class) as $declaration) {
            foreach ($declaration->getAttributes(Csrf::class) as $attribute) {
                $csrf = $attribute->newInstance();
                $id ??= $csrf->id;
                $exempt = $exempt || ($csrf->disabled && $declaration->getName() === $class->getName());
            }
        }

        return [$exempt, $id ?? $this->defaultCsrfId];
    }

    /**
     * The `#[Csrf]` of a closure or a function, which is its own body.
     *
     * @return array{0: bool, 1: string}
     */
    private function functionCsrf(ReflectionFunction $function): array
    {
        foreach ($function->getAttributes(Csrf::class) as $attribute) {
            $csrf = $attribute->newInstance();

            return [$csrf->disabled, $csrf->id ?? $this->defaultCsrfId];
        }

        return [false, $this->defaultCsrfId];
    }

    /**
     * The `[object-or-class, method]` a named closure stands for: a
     * first-class callable of a method (or of `__call`/`__callStatic`) is read
     * as that action. Null for an anonymous closure.
     *
     * @return null|array{0: object|string, 1: string}
     */
    private function closureAction(ReflectionFunction $function): ?array
    {
        if ($function->isAnonymous()) {
            return null;
        }

        $name = $function->getName();
        $bound = $function->getClosureThis();

        if (is_object($bound)) {
            return [$bound, $name];
        }

        // A static action reached through a subclass is read through that
        // subclass (the class it was called on), not through the class that
        // declares the method: the subclass carries its own #[Auth].
        $scope = $function->getClosureCalledClass() ?? $function->getClosureScopeClass();

        if ($scope instanceof ReflectionClass) {
            return [$scope->getName(), $name];
        }

        return null;
    }
}

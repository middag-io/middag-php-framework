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
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\Framework\Http\Routing\ActionPath;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;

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
 * - `#[Auth]` on an interface is refused with a `LogicException`.
 *
 * Any callable the route resolves is read. A callable of a controller action is
 * read as that action; an anonymous closure, or a function, is read from its own
 * attributes only. No handler needs an interface to be gated.
 *
 * @api
 */
final readonly class AccessRequirementReader
{
    private ActionPath $path;

    public function __construct()
    {
        $this->path = new ActionPath();
    }

    /**
     * @throws LogicException when an implemented interface declares #[Auth]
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

            return null === $action ? $this->fromAttributes($function->getAttributes(Auth::class)) : $this->forAction($action[0], $action[1]);
        }

        if (is_object($controller) && method_exists($controller, '__invoke')) {
            return $this->forAction($controller, '__invoke');
        }

        if (is_string($controller) && function_exists($controller)) {
            return $this->fromAttributes((new ReflectionFunction($controller))->getAttributes(Auth::class));
        }

        throw new LogicException(sprintf('The access of a %s handler cannot be read; route a controller action, an invokable or a closure.', get_debug_type($controller)));
    }

    /**
     * @throws LogicException when an implemented interface declares #[Auth]
     */
    public function forAction(object|string $controller, string $method): AccessRequirements
    {
        $this->path->refuseInterfaceAttribute($controller, $method, Auth::class);

        $class = new ReflectionClass($controller);
        $methods = $this->path->methodPrototypes($class, $method);
        $methodProtects = false;

        foreach ($methods as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                $auth = $attribute->newInstance();

                if (!$auth->login && $this->path->declaredInBody($declaration, $class)) {
                    return AccessRequirements::optOut();
                }

                $methodProtects = $methodProtects || $auth->login;
            }
        }

        if (!$methodProtects) {
            foreach ($class->getAttributes(Auth::class) as $attribute) {
                if (!$attribute->newInstance()->login) {
                    return AccessRequirements::optOut();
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

        return [] === $protecting ? AccessRequirements::undeclared() : $this->join($protecting);
    }

    /**
     * The declarations of a closure or a function, which is its own body: an
     * opt-out on it wins outright.
     *
     * @param list<ReflectionAttribute<Auth>> $attributes
     */
    private function fromAttributes(array $attributes): AccessRequirements
    {
        $protecting = [];

        foreach ($attributes as $attribute) {
            if (!$attribute->newInstance()->login) {
                return AccessRequirements::optOut();
            }

            $protecting[] = $attribute;
        }

        return [] === $protecting ? AccessRequirements::undeclared() : $this->join($protecting);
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

        return new AccessRequirements(true, array_values($requirements), AccessSource::Declared);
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
     * The `[object-or-class, method]` a named closure stands for: a
     * first-class callable of a method (or of `__call`/`__callStatic`) is read
     * as that action. Null for an anonymous closure.
     *
     * @return null|array{0: object|string, 1: string}
     */
    private function closureAction(ReflectionFunction $function): ?array
    {
        $name = $function->getName();

        // An anonymous closure is "{closure}" (PHP 8.3, namespaced as
        // "Ns\{closure}") or "{closure:file:line}" (PHP 8.4 on).
        if (str_contains($name, '{closure')) {
            return null;
        }

        $bound = $function->getClosureThis();
        $scope = $function->getClosureScopeClass();

        if (is_object($bound)) {
            return [$bound, $name];
        }

        if ($scope instanceof ReflectionClass) {
            return [$scope->getName(), $name];
        }

        return null;
    }
}

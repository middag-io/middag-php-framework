<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\Framework\Http\Contract\ControllerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;

/**
 * Reads the declarative attributes of an action along its whole effective
 * path: the executed method and its prototypes (the same method on each
 * ancestor and in each trait, aliases included), the concrete class, its
 * ancestors and their traits, nested traits included.
 *
 * It is the one reader of `#[Auth]` and `#[Middleware]` for the access
 * listener, the route middleware listener and the route loader. It is public
 * so a test (or an adapter listener) asks it instead of reflecting into a
 * kernel.
 *
 * @api
 */
final class ActionAttributeReader
{
    /**
     * Resolve the effective #[Auth] attribute for an action.
     *
     * PHP does not inherit attributes, so the kernel collects every #[Auth] on
     * the action's effective path: the executed method and its prototypes (the
     * same method on each ancestor and in each trait, aliases included), the
     * concrete class, its ancestors, and the traits of all of them, nested
     * traits included. Then:
     *  - opt-out: `login: false` counts only when declared in the body of the
     *    concrete class, on the class or on a method the concrete class declares.
     *    A valid opt-out on that method wins; a valid opt-out on the class wins
     *    only when no declaration of the action (the executed method or any of
     *    its prototypes) protects it. Any other opt-out (ancestor, trait,
     *    inherited method) is ignored;
     *  - protection is joined: login is required if any declaration requires it,
     *    capabilities and requirements are the union of all of them. Each
     *    requirement carries the scope of the declaration that brought it in
     *    `declarationScope()` (null where that declaration set none), never in
     *    its options, so an ancestor's capability keeps its scope;
     *    the joined `context` and `instanceId` (the string surface) come from the
     *    nearest declaration that sets them (method-level before class-level,
     *    concrete before ancestors).
     * An #[Auth] on an interface is refused with a LogicException instead of
     * being ignored. Null when no protection applies.
     *
     * @throws LogicException when an implemented interface declares #[Auth]
     */
    public function auth(object|string $controller, string $method): ?Auth
    {
        $this->refuseInterfaceAttribute($controller, $method, Auth::class);

        $class = new ReflectionClass($controller);
        $methods = $this->methodPrototypes($class, $method);
        $classes = $this->classLineage($class);

        // Opt-out, only when explicit in the concrete class body. On the executed
        // method declared there it wins outright.
        $methodProtects = false;

        foreach ($methods as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                $auth = $attribute->newInstance();

                if (!$auth->login && $this->declaredInBody($declaration, $class)) {
                    return $auth;
                }

                $methodProtects = $methodProtects || $auth->login;
            }
        }

        // On the concrete class it wins only when no declaration of the action
        // (the executed method or any of its prototypes) protects it.
        if (!$methodProtects) {
            foreach ($class->getAttributes(Auth::class) as $attribute) {
                $auth = $attribute->newInstance();

                if (!$auth->login) {
                    return $auth;
                }
            }
        }

        // Protection, joined over the whole path, nearest first.
        $attributes = [];

        foreach ([...$methods, ...$classes] as $declaration) {
            foreach ($declaration->getAttributes(Auth::class) as $attribute) {
                if ($attribute->newInstance()->login) {
                    $attributes[] = $attribute;
                }
            }
        }

        return $attributes === [] ? null : $this->joinAuth($attributes);
    }

    /**
     * Read the middleware ids declared via #[Middleware] on an action.
     *
     * Class-level declarations come first (outermost), then method-level, each in
     * declaration order; the attribute is repeatable so several accumulate.
     * Both levels accumulate along the whole path, never replace: class-level
     * from the root ancestor down to the controller (traits included), then
     * method-level from the root ancestor's declaration of the action down to
     * the executed one (trait methods and aliases included). The same id is kept
     * once, at its outermost position; {@see RouteMiddlewareStack} owns the merge
     * with the route-default chain. An interface that declares #[Middleware] is
     * refused.
     *
     * @return list<string>
     */
    public function middlewareIds(object|string $controller, string $method): array
    {
        $this->refuseInterfaceAttribute($controller, $method, Middleware::class);

        $class = new ReflectionClass($controller);

        // Root first: the lineage is nearest first, so it is walked in reverse.
        $declarations = [
            ...array_reverse($this->classLineage($class)),
            ...array_reverse($this->methodPrototypes($class, $method)),
        ];

        $ids = [];

        foreach ($declarations as $declaration) {
            foreach ($declaration->getAttributes(Middleware::class) as $attribute) {
                foreach ($attribute->newInstance()->middleware as $id) {
                    if (!in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Whether any #[Auth] (protection or opt-out) appears on the handler's path.
     */
    public function declaresAnyAuth(object|string $handler, string $method): bool
    {
        $class = new ReflectionClass($handler);

        foreach ([...$this->methodPrototypes($class, $method), ...$this->classLineage($class)] as $declaration) {
            if ($declaration->getAttributes(Auth::class) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `[object-or-class, method]` an action the kernel is about to call
     * stands for, so its attributes can be read, or null for an anonymous
     * closure (it has no attributes of its own on a path).
     *
     * - `[object, method]`, an invokable object and `'Class::method'` (the
     *   shape Symfony's resolver returns for a static action) read as they are;
     * - a named closure bound to a controller (a first-class callable of one of
     *   its actions, `__call` included) stands for `[controller, action]`;
     * - a closure that declares `#[Auth]` or `#[Middleware]` is refused:
     *   closures are not gated, so the declaration would be silently ignored;
     * - a named closure of a controller class, or of a class that declares
     *   `#[Auth]` anywhere on its path (static actions, `__callStatic`), is
     *   refused.
     *
     * @return null|array{0: object|string, 1: string}
     *
     * @throws LogicException
     */
    public function actionOf(mixed $controller): ?array
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            [$class, $method] = explode('::', $controller, 2);

            return '' !== $class && '' !== $method ? [$class, $method] : null;
        }

        if (is_array($controller) && 2 === count($controller) && (is_object($controller[0]) || is_string($controller[0])) && is_string($controller[1])) {
            return [$controller[0], $controller[1]];
        }

        if ($controller instanceof Closure) {
            return $this->closureAction($controller);
        }

        if (is_object($controller) && method_exists($controller, '__invoke')) {
            return [$controller, '__invoke'];
        }

        return null;
    }

    /**
     * Refuses a handler that is not a controller instance but declares
     * `#[Auth]`: the kernel can apply `#[Auth]` only to a controller, so running
     * it would skip the declared protection.
     *
     * @throws LogicException
     */
    public function refuseUncheckedHandler(object|string $handler, string $method): void
    {
        if (!$this->auth($handler, $method) instanceof Auth && !$this->declaresAnyAuth($handler, $method)) {
            return;
        }

        throw new LogicException(sprintf(
            'Handler %s::%s() declares #[Auth] but is not a %s instance, so the kernel cannot apply it; make it a controller or protect the route with middleware.',
            is_object($handler) ? $handler::class : $handler,
            $method,
            ControllerInterface::class,
        ));
    }

    /**
     * Join protecting #[Auth] declarations, nearest first: login required, the
     * union of capabilities and requirements, and the nearest declared context
     * and instance id.
     *
     * @param non-empty-list<ReflectionAttribute<Auth>> $attributes
     */
    private function joinAuth(array $attributes): Auth
    {
        $requirements = [];
        $context = null;
        $instanceId = null;

        foreach ($attributes as $attribute) {
            $auth = $attribute->newInstance();
            $arguments = $attribute->getArguments();

            $declaresContext = array_key_exists('context', $arguments) || array_key_exists(2, $arguments);
            $declaresInstanceId = array_key_exists('instanceId', $arguments) || array_key_exists(3, $arguments);

            // Each requirement carries the scope of the declaration that brought
            // it, apart from its options; the attribute defaults are not a
            // declared scope. Any scope the requirement claimed is replaced.
            $scope = new DeclarationScope(
                $declaresContext ? $auth->context : null,
                $declaresInstanceId ? $auth->instanceId : null,
            );

            foreach ($auth->requirements as $requirement) {
                $scoped = $requirement->withDeclarationScope($scope);
                $requirements[$this->requirementIdentity($scoped)] ??= $scoped;
            }

            if ($context === null && $declaresContext) {
                $context = $auth->context;
            }

            if ($instanceId === null && $declaresInstanceId) {
                $instanceId = $auth->instanceId;
            }
        }

        return new Auth(
            login: true,
            context: $context ?? 'system',
            instanceId: $instanceId ?? 0,
            requirements: array_values($requirements),
        );
    }

    /**
     * A stable identity for a capability requirement, used to de-duplicate the union.
     */
    private function requirementIdentity(CapabilityRequirement $requirement): string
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
     * Every declaration of $method on the effective path, nearest first: for
     * the concrete class and then each parent class, the method declared in that
     * class's body, then the method declared in each of its traits (nested
     * traits and aliases included).
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function methodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            if ($current->hasMethod($method)) {
                $declaration = $current->getMethod($method);

                // Read the method as its declaring class sees it, whether written
                // there or copied from a trait: the union is idempotent, so a
                // misjudged copy can only protect more, never less.
                if (strcasecmp($declaration->getDeclaringClass()->getName(), $current->getName()) === 0) {
                    $found[] = $declaration;
                }
            }

            array_push($found, ...$this->traitMethodPrototypes($current, $method));
        }

        return $found;
    }

    /**
     * Declarations of $method (or of the trait method aliased to it) in the
     * traits a class or trait uses, nested traits included.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function traitMethodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];
        $aliases = $class->getTraitAliases();

        foreach ($class->getTraits() as $trait) {
            $names = [$method];

            foreach ($aliases as $alias => $original) {
                [$traitName, $originalMethod] = explode('::', $original, 2);

                if (strcasecmp($alias, $method) === 0 && strcasecmp($traitName, $trait->getName()) === 0) {
                    $names[] = $originalMethod;
                }
            }

            foreach (array_unique(array_map(strtolower(...), $names)) as $name) {
                if ($trait->hasMethod($name) && strcasecmp($trait->getMethod($name)->getDeclaringClass()->getName(), $trait->getName()) === 0) {
                    $found[] = $trait->getMethod($name);
                }
            }

            array_push($found, ...$this->traitMethodPrototypes($trait, $method));
        }

        return $found;
    }

    /**
     * The concrete class, its traits (nested included), then each parent class
     * and its traits, nearest first.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function classLineage(ReflectionClass $class): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            $found[] = $current;
            array_push($found, ...$this->traitLineage($current));
        }

        return $found;
    }

    /**
     * The traits a class or trait uses, each followed by its own nested traits.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function traitLineage(ReflectionClass $class): array
    {
        $found = [];

        foreach ($class->getTraits() as $trait) {
            $found[] = $trait;
            array_push($found, ...$this->traitLineage($trait));
        }

        return $found;
    }

    /**
     * Whether a method is declared by the given class or trait itself: its
     * declaring class is that class, and it is not imported from any trait the
     * class uses (directly or under an alias). A method the class writes to
     * override a trait method is its own. Used only to validate an opt-out, so a
     * misjudged trait copy can only deny an opt-out, never drop protection.
     *
     * @param ReflectionClass<object> $class
     */
    private function declaredInBody(ReflectionMethod $method, ReflectionClass $class): bool
    {
        if (strcasecmp($method->getDeclaringClass()->getName(), $class->getName()) !== 0) {
            return false;
        }

        return !$this->importedFromTrait($method, $class);
    }

    /**
     * Whether $method, as the class sees it, is a trait method imported into the
     * class rather than one the class declares: the same function as a trait
     * method of that name, or of the method aliased to that name.
     *
     * @param ReflectionClass<object> $class
     */
    private function importedFromTrait(ReflectionMethod $method, ReflectionClass $class): bool
    {
        $candidates = [];

        foreach ($class->getTraitAliases() as $alias => $original) {
            if (strcasecmp($alias, $method->getName()) === 0) {
                [$traitName, $originalMethod] = explode('::', $original, 2);
                $candidates[] = [$traitName, $originalMethod];
            }
        }

        foreach ($class->getTraits() as $trait) {
            $candidates[] = [$trait->getName(), $method->getName()];
        }

        foreach ($candidates as [$traitName, $traitMethod]) {
            if (!method_exists($traitName, $traitMethod)) {
                continue;
            }

            $source = new ReflectionMethod($traitName, $traitMethod);

            // A trait method copied into the class keeps the trait's doc comment,
            // file and position; a method the class writes itself does not.
            if ($source->getFileName() === $method->getFileName()
                && $source->getStartLine() === $method->getStartLine()
                && $source->getEndLine() === $method->getEndLine()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse a protection attribute declared on an implemented interface. The
     * attribute targets classes, so PHP accepts it there, but the kernel never
     * reads interfaces: failing loudly beats a guard that is silently ignored.
     *
     * @param class-string $attribute
     *
     * @throws LogicException
     */
    private function refuseInterfaceAttribute(object|string $controller, string $method, string $attribute): void
    {
        foreach ((new ReflectionClass($controller))->getInterfaces() as $interface) {
            $onMethod = $interface->hasMethod($method) && $interface->getMethod($method)->getAttributes($attribute) !== [];

            if ($interface->getAttributes($attribute) !== [] || $onMethod) {
                throw new LogicException(sprintf(
                    'Interface %s declares #[%s], which the kernel does not read on interfaces; declare it on the controller class, a parent class or a trait.',
                    $interface->getName(),
                    (new ReflectionClass($attribute))->getShortName(),
                ));
            }
        }
    }

    /**
     * @return null|array{0: object|string, 1: string}
     */
    private function closureAction(Closure $closure): ?array
    {
        $function = new ReflectionFunction($closure);
        $name = $function->getName();
        $bound = $function->getClosureThis();
        $scope = $function->getClosureScopeClass();
        $named = !str_starts_with($name, '{closure') || $this->answersName($bound, $scope, $name);

        // A named closure bound to a controller is one of its actions.
        if ($named && $bound instanceof ControllerInterface) {
            return [$bound, $name];
        }

        // Closures are not gated: protection declared on one is refused.
        if ([] !== $function->getAttributes(Auth::class) || [] !== $function->getAttributes(Middleware::class)) {
            throw new LogicException('A closure handler declares #[Auth] or #[Middleware], but closures are not gated; protect the route with middleware.');
        }

        // A named closure of a controller class, or under #[Auth], is refused.
        $guarded = $named && (
            ($scope instanceof ReflectionClass && ($scope->implementsInterface(ControllerInterface::class) || $this->declaresAnyAuth($scope->getName(), $name)))
            || (is_object($bound) && $this->declaresAnyAuth($bound, $name))
        );

        if ($guarded) {
            throw new LogicException(sprintf(
                'Closure of %s::%s() cannot pass the #[Auth] gate; route it as [object, method] on a %s instance or protect the route with middleware.',
                $scope instanceof ReflectionClass ? $scope->getName() : (is_object($bound) ? $bound::class : 'unknown'),
                $name,
                ControllerInterface::class,
            ));
        }

        return null;
    }

    /**
     * Whether the closure's bound object or scope answers `$name` itself, by a
     * real method or by `__call`/`__callStatic` (so a "{closure}" name is not
     * proof of an anonymous function).
     *
     * @param null|ReflectionClass<object> $scope
     */
    private function answersName(?object $bound, ?ReflectionClass $scope, string $name): bool
    {
        $class = is_object($bound) ? new ReflectionClass($bound) : $scope;

        return $class instanceof ReflectionClass
            && ($class->hasMethod($name) || $class->hasMethod('__call') || $class->hasMethod('__callStatic'));
    }
}

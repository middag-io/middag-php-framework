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

use LogicException;
use ReflectionClass;
use ReflectionMethod;

/**
 * The effective path of an action: the declarations of the executed method on
 * the concrete class, its ancestors and their traits, and the class lineage.
 * PHP does not inherit attributes, so the readers of `#[Auth]` and
 * `#[Middleware]` walk this path themselves, and so can a host that reads its
 * own attributes on the same path.
 *
 * @api
 */
final class ActionPath
{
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
    public function methodPrototypes(ReflectionClass $class, string $method): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            array_push($found, ...$this->methodPrototypesOf($current, $method));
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
    public function classLineage(ReflectionClass $class): array
    {
        $found = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            $found[] = $current;
            array_push($found, ...$this->traitLineage($current));
        }

        return $found;
    }

    /**
     * The one declaration of an attribute that holds for an action, where the
     * nearest wins and they do not add up. First the method that runs; then, for
     * the concrete class and each parent class, the method that it replaced and
     * the class itself, with their traits. A method that is written again without
     * the attribute keeps the one it had.
     *
     * @template T of object
     *
     * @param class-string<T> $attribute
     *
     * @return null|T
     */
    public function nearest(object|string $controller, string $method, string $attribute): ?object
    {
        $class = ControllerReflection::of($controller);
        $places = $class->hasMethod($method) ? [$class->getMethod($method)] : [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            array_push(
                $places,
                ...$this->methodPrototypesOf($current, $method),
                ...[$current],
                ...$this->traitLineage($current),
            );
        }

        foreach ($places as $place) {
            $declared = $place->getAttributes($attribute);

            if ($declared !== []) {
                return $declared[0]->newInstance();
            }
        }

        return null;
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
    public function declaredInBody(ReflectionMethod $method, ReflectionClass $class): bool
    {
        if (strcasecmp($method->getDeclaringClass()->getName(), $class->getName()) !== 0) {
            return false;
        }

        return !$this->importedFromTrait($method, $class);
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
    public function refuseInterfaceAttribute(object|string $controller, string $method, string $attribute): void
    {
        foreach (ControllerReflection::of($controller)->getInterfaces() as $interface) {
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
     * The declarations of $method in one class: its body, then its traits.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    private function methodPrototypesOf(ReflectionClass $class, string $method): array
    {
        $found = [];

        if ($class->hasMethod($method)) {
            $declaration = $class->getMethod($method);

            // Read the method as its declaring class sees it, whether written
            // there or copied from a trait: the union is idempotent, so a
            // misjudged copy can only protect more, never less.
            if (strcasecmp($declaration->getDeclaringClass()->getName(), $class->getName()) === 0) {
                $found[] = $declaration;
            }
        }

        array_push($found, ...$this->traitMethodPrototypes($class, $method));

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
}

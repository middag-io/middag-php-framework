<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Resolver;

use Middag\Framework\Http\Contract\MethodArgumentResolverInterface;
use ReflectionParameter;
use RuntimeException;

/**
 * Default Value Resolver.
 *
 * Port of Symfony's DefaultValueResolver: an argument with a default value
 * gets it, and a typed nullable argument that is not variadic gets `null`.
 * An untyped argument is not nullable here, as in Symfony.
 *
 * The kernel applies it after the chain when no other resolver supports the
 * argument, and the route value resolvers apply it when the route carries no
 * value of the argument's name.
 *
 * @internal
 *
 * @see MethodArgumentResolverInterface
 */
final class DefaultValueResolver implements MethodArgumentResolverInterface
{
    public function supports(ReflectionParameter $parameter): bool
    {
        if ($parameter->isDefaultValueAvailable()) {
            return true;
        }

        return $parameter->hasType() && $parameter->allowsNull() && !$parameter->isVariadic();
    }

    /**
     * @param array<string, mixed> $routeParams
     */
    public function resolve(ReflectionParameter $parameter, array $routeParams): mixed
    {
        return $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
    }

    /**
     * The value of an argument whose name the route does not carry: its
     * default, `null` when it is nullable, an error otherwise.
     *
     * @throws RuntimeException when the argument has no default and is not nullable
     */
    public static function absent(ReflectionParameter $parameter): mixed
    {
        $default = new self();

        if ($default->supports($parameter)) {
            return $default->resolve($parameter, []);
        }

        throw new RuntimeException(sprintf("Route parameter '%s' is missing and has no default value.", $parameter->getName()));
    }
}

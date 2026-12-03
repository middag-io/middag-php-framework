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
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route Parameter Resolver.
 *
 * Resolves parameters mapped from the route definition (e.g., {id}, {slug}).
 * Acts as a fallback for scalar types (int, string) or untyped arguments.
 *
 * A value typed `int`, `float`, `bool` or `string` is coerced the way Symfony's
 * RequestAttributeValueResolver coerces it: as PHP would when passing it to the
 * typed argument, so a zero-padded `06` still resolves to `6`, while a value
 * that cannot be coerced (`abc` for an `int`, an overflowing integer, `maybe`
 * for a `bool`) is a {@see NotFoundHttpException} (404) instead of a silent
 * `0`, `0.0` or `false`. A `null` value reaches a nullable parameter as `null`.
 * Without a route value, the parameter gets its default, or `null` when it is
 * typed and nullable (Symfony's DefaultValueResolver).
 *
 * @internal
 *
 * @see MethodArgumentResolverInterface
 */
final class RouteParameterResolver implements MethodArgumentResolverInterface
{
    /**
     * Indicates whether this resolver should handle the parameter.
     *
     * @param ReflectionParameter $parameter
     *
     * @return bool
     */
    public function supports(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        // 1. If it has no type, assume it's a route scalar.
        if (!$type instanceof ReflectionType) {
            return true;
        }

        // 2. If it is a built-in type (string, int, bool), it's likely a route param.
        // We AVOID handling Objects/Classes here to prevent stealing Service Injection.
        return $type instanceof ReflectionNamedType && $type->isBuiltin();
    }

    /**
     * Resolve the scalar/route parameter, applying type casting when needed.
     *
     * @param ReflectionParameter  $parameter
     * @param array<string, mixed> $routeParams
     *
     * @throws RuntimeException      when the parameter is missing and no default is provided
     * @throws NotFoundHttpException when the value cannot be coerced to the declared scalar type
     */
    public function resolve(ReflectionParameter $parameter, array $routeParams): mixed
    {
        $name = $parameter->getName();

        // 1. Check strict match in route parameters
        if (array_key_exists($name, $routeParams)) {
            $value = $routeParams[$name];

            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType) {
                return self::coerce($name, $type, $value);
            }

            return $value;
        }

        // 2. Fallback to the default value, or null for a typed nullable argument
        return DefaultValueResolver::absent($parameter);
    }

    /**
     * Coerce a route value to the declared scalar type, or answer a 404.
     *
     * Mirrors PHP's coercive passing of a value to a typed argument (the rule
     * Symfony's RequestAttributeValueResolver applies), written out because
     * this file runs under strict types.
     *
     * The kernel coerces each value of a variadic argument through it too.
     *
     * @throws NotFoundHttpException when the value cannot be coerced
     */
    public static function coerce(string $name, ReflectionNamedType $type, mixed $value): mixed
    {
        if (null === $value && $type->allowsNull()) {
            return null;
        }

        $coerced = match ($type->getName()) {
            'string' => \is_scalar($value) || $value instanceof Stringable ? (string) $value : null,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOL, ['flags' => FILTER_NULL_ON_FAILURE | FILTER_REQUIRE_SCALAR]),
            'int' => self::coerceInt($value),
            'float' => self::coerceFloat($value),
            default => $value,
        };

        if (null === $coerced) {
            throw new NotFoundHttpException(sprintf('The value for the "%s" route parameter is invalid.', $name));
        }

        return $coerced;
    }

    /**
     * An int, a bool, an integral float in range or a numeric string with an
     * integral value in range; null for anything else.
     */
    public static function coerceInt(mixed $value): ?int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_bool($value)) {
            return (int) $value;
        }

        if (\is_string($value)) {
            if (!is_numeric($value)) {
                return null;
            }

            $value += 0;

            if (\is_int($value)) {
                return $value;
            }
        }

        if (\is_float($value) && is_finite($value) && floor($value) === $value
            && $value >= (float) PHP_INT_MIN && $value < (float) PHP_INT_MAX) {
            return (int) $value;
        }

        return null;
    }

    /**
     * A float, an int, a bool or a numeric string; null for anything else.
     */
    private static function coerceFloat(mixed $value): ?float
    {
        if (\is_float($value) || \is_int($value) || \is_bool($value)) {
            return (float) $value;
        }

        return \is_string($value) && is_numeric($value) ? (float) $value : null;
    }
}

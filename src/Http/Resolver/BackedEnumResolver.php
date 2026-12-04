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

use BackedEnum;
use LogicException;
use Middag\Framework\Http\Contract\MethodArgumentResolverInterface;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use TypeError;
use ValueError;

/**
 * Backed Enum Resolver.
 *
 * Port of Symfony's BackedEnumValueResolver: an argument typed with a backed
 * enum gets the case whose backing value is the route value of the same name.
 * A value that is no case of the enum is a {@see NotFoundHttpException} (404).
 * A route value `null` is passed as `null`, a case as itself. A numeric string
 * reaches an int-backed enum as PHP would pass it to an `int` (`01` is `1`).
 * Without a route value, the argument gets its default, or `null` when it is
 * nullable.
 *
 * @internal
 *
 * @see MethodArgumentResolverInterface
 */
final class BackedEnumResolver implements MethodArgumentResolverInterface
{
    public function supports(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && !$parameter->isVariadic()
            && is_subclass_of($type->getName(), BackedEnum::class);
    }

    /**
     * @param array<string, mixed> $routeParams
     *
     * @throws NotFoundHttpException when the value is no case of the enum
     * @throws LogicException        when the value is neither an int nor a string
     * @throws RuntimeException      when there is no value, no default and the argument is not nullable
     */
    public function resolve(ReflectionParameter $parameter, array $routeParams): mixed
    {
        $name = $parameter->getName();

        if (!array_key_exists($name, $routeParams)) {
            return DefaultValueResolver::absent($parameter);
        }

        $value = $routeParams[$name];

        if (null === $value || $value instanceof BackedEnum) {
            return $value;
        }

        /** @var ReflectionNamedType $type */
        $type = $parameter->getType();

        /** @var class-string<BackedEnum> $enum */
        $enum = $type->getName();

        if (!\is_int($value) && !\is_string($value)) {
            throw new LogicException(sprintf('Could not resolve the "%s $%s" controller argument: expecting an int or string, got "%s".', $enum, $name, get_debug_type($value)));
        }

        if (\is_string($value) && 'int' === (string) (new ReflectionEnum($enum))->getBackingType()) {
            $value = RouteParameterResolver::coerceInt($value) ?? $value;
        } elseif (\is_int($value) && 'string' === (string) (new ReflectionEnum($enum))->getBackingType()) {
            $value = (string) $value;
        }

        try {
            return $enum::from($value);
        } catch (TypeError|ValueError $error) {
            // Symfony appends the ValueError text, which echoes the raw input and
            // the enum class; the client only gets the parameter name here.
            throw new NotFoundHttpException(sprintf('The value for the "%s" parameter is invalid.', $name), $error);
        }
    }
}

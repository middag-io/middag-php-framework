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

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use LogicException;
use Middag\Framework\Http\Contract\MethodArgumentResolverInterface;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Date Time Resolver.
 *
 * Port of Symfony's DateTimeValueResolver, without a clock: an argument typed
 * `DateTimeInterface` (built as `DateTimeImmutable`), `DateTime`,
 * `DateTimeImmutable` or a subclass gets the route value of the same name
 * parsed as a date. A non-negative integer is a Unix timestamp. A date that
 * cannot be parsed is a {@see NotFoundHttpException} (404). An empty value is
 * `null` for a nullable argument and the current time otherwise. Without a
 * route value, the argument gets its default, or `null` when it is nullable.
 *
 * Symfony's `#[MapDateTime]` is not supported: the kernel refuses it.
 *
 * @internal
 *
 * @see MethodArgumentResolverInterface
 */
final class DateTimeResolver implements MethodArgumentResolverInterface
{
    public function supports(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && !$parameter->isVariadic()
            && is_a($type->getName(), DateTimeInterface::class, true);
    }

    /**
     * @param array<string, mixed> $routeParams
     *
     * @throws NotFoundHttpException when the value is not a valid date
     * @throws LogicException        when the value is neither a scalar nor a date
     * @throws RuntimeException      when there is no value, no default and the argument is not nullable
     */
    public function resolve(ReflectionParameter $parameter, array $routeParams): mixed
    {
        $name = $parameter->getName();

        if (!array_key_exists($name, $routeParams)) {
            return DefaultValueResolver::absent($parameter);
        }

        $value = $routeParams[$name];

        /** @var ReflectionNamedType $type */
        $type = $parameter->getType();

        /** @var class-string<DateTime|DateTimeImmutable> $class */
        $class = DateTimeInterface::class === $type->getName() ? DateTimeImmutable::class : $type->getName();

        if (!$value) {
            return $parameter->allowsNull() ? null : new $class();
        }

        if ($value instanceof DateTimeInterface) {
            return $value instanceof $class ? $value : $class::createFromInterface($value);
        }

        if (!\is_scalar($value)) {
            throw new LogicException(sprintf('Could not resolve the "%s $%s" controller argument: expecting a string, got "%s".', $type->getName(), $name, get_debug_type($value)));
        }

        $value = (string) $value;

        if (false !== filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])) {
            $value = '@' . $value;
        }

        try {
            return new $class($value);
        } catch (Exception $exception) {
            throw new NotFoundHttpException(sprintf('Invalid date given for parameter "%s".', $name), $exception);
        }
    }
}

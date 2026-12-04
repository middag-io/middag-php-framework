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

use InvalidArgumentException;
use Middag\Framework\Http\Contract\MethodArgumentResolverInterface;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\AbstractUid;

/**
 * Uid Resolver.
 *
 * Port of Symfony's UidValueResolver: an argument typed with a Symfony Uid
 * class (`Uuid`, `Ulid` or a subclass) gets the route value of the same name
 * through `fromString()`. A string that is not a valid uid of that class is a
 * {@see NotFoundHttpException} (404). Without a string route value, the
 * argument gets its default, or `null` when it is nullable.
 *
 * @internal
 *
 * @see MethodArgumentResolverInterface
 */
final class UidResolver implements MethodArgumentResolverInterface
{
    public function supports(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && !$parameter->isVariadic()
            && is_subclass_of($type->getName(), AbstractUid::class);
    }

    /**
     * @param array<string, mixed> $routeParams
     *
     * @throws NotFoundHttpException when the value is not a valid uid
     * @throws RuntimeException      when there is no value, no default and the argument is not nullable
     */
    public function resolve(ReflectionParameter $parameter, array $routeParams): mixed
    {
        $value = $routeParams[$parameter->getName()] ?? null;

        if (!\is_string($value)) {
            return DefaultValueResolver::absent($parameter);
        }

        /** @var ReflectionNamedType $type */
        $type = $parameter->getType();

        /** @var class-string<AbstractUid> $class */
        $class = $type->getName();

        try {
            return $class::fromString($value);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new NotFoundHttpException(sprintf('The uid for the "%s" parameter is invalid.', $parameter->getName()), $invalidArgumentException);
        }
    }
}

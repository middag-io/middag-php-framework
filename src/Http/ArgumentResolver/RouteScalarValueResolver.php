<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\ArgumentResolver;

use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use TypeError;

/**
 * Yields a non-variadic argument's value from the request attributes, with the
 * behaviour Symfony 8.1 gives its own attribute resolver on both supported
 * lines: a value that cannot become the declared scalar type (`abc` for an
 * `int`, an overflowing integer, `maybe` for a `bool`) answers 404 instead of
 * reaching the action as a PHP `TypeError` (a 500), which is what Symfony 7.4
 * does.
 *
 * - a variadic argument, or a name that is not a request attribute, resolves
 *   to nothing;
 * - `null` reaches a nullable argument as `null`;
 * - no type, a union type or an intersection type gets the raw value;
 * - `string` takes a scalar or a `Stringable`; `bool` uses
 *   `FILTER_VALIDATE_BOOL`; `int` and `float` coerce as PHP does for a typed
 *   argument, so `06` becomes `6`. Unlike Symfony, a fraction for an `int`
 *   (`1.9`) is a 404, and never cut to `1`.
 *
 * @internal
 */
final class RouteScalarValueResolver implements ValueResolverInterface
{
    /**
     * @return list<mixed>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        if ($argument->isVariadic()) {
            return [];
        }

        $name = $argument->getName();

        if (!$request->attributes->has($name)) {
            return [];
        }

        $value = $request->attributes->get($name);

        if ($value === null && $argument->isNullable()) {
            return [null];
        }

        $type = $argument->getType();

        // No type declaration or a complex type: fall back to the raw value.
        if ($type === null || str_contains($type, '|') || str_contains($type, '&')) {
            return [$value];
        }

        if ($type === 'string') {
            if (!is_scalar($value) && !$value instanceof Stringable) {
                throw $this->invalid($name);
            }

            $value = (string) $value;
        } elseif ($type === 'bool') {
            $value = filter_var($value, FILTER_VALIDATE_BOOL, ['flags' => FILTER_NULL_ON_FAILURE | FILTER_REQUIRE_SCALAR]);

            if ($value === null) {
                throw $this->invalid($name);
            }
        } elseif ($type === 'int' || $type === 'float') {
            // Coerce as PHP would for the typed argument, so a zero-padded "06"
            // still resolves to 6 while a value that would raise a TypeError
            // (overflow, "abc") becomes a 404. The cast goes through
            // call_user_func() because a callback invoked by an internal
            // function uses weak typing even in a strict_types file, which is
            // the mode the kernel calls the action in.
            // PHP cuts 1.9 to 1 for an int, with a deprecation. That is another
            // number, so it is refused; 1.0 is 1.
            if ($type === 'int' && is_numeric($value) && floor((float) $value) !== (float) $value) {
                throw $this->invalid($name);
            }

            try {
                $value = $type === 'int'
                    ? call_user_func(static fn (int $v): int => $v, $value)
                    : call_user_func(static fn (float $v): float => $v, $value);
            } catch (TypeError) {
                throw $this->invalid($name);
            }
        }

        return [$value];
    }

    private function invalid(string $name): NotFoundHttpException
    {
        return new NotFoundHttpException(sprintf('The value for the "%s" route parameter is invalid.', $name));
    }
}

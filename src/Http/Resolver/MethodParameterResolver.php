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

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\MethodArgumentResolverInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;

/**
 * Method Parameter Resolver.
 *
 * Resolves controller method and route closure arguments using a chain of
 * argument resolvers, by parameter name, as Symfony's ArgumentResolver does.
 * The first resolver that supports a parameter provides its value. A
 * parameter no resolver supports gets its default value, or `null` when it is
 * typed and nullable (Symfony's DefaultValueResolver); otherwise resolution
 * fails. A variadic parameter whose name the route carries gets the route
 * value spread (Symfony's VariadicValueResolver). A parameter that carries
 * one of Symfony's value resolver attributes (`#[MapQueryParameter]`,
 * `#[MapRequestPayload]` and the other `#[Map*]`, `#[ValueResolver]`) is a
 * LogicException: the attribute would otherwise be ignored.
 * Includes reflection caching for controller methods to avoid overhead on
 * repeated calls.
 *
 * @internal
 *
 * @see MethodArgumentResolverInterface
 */
class MethodParameterResolver
{
    /**
     * Cache of reflection parameters indexed by controller signature.
     *
     * @var array<string, array<int, ReflectionParameter>>
     */
    private static array $cache = [];

    /**
     * @param array<MethodArgumentResolverInterface> $resolvers ordered list of resolvers
     */
    public function __construct(
        private readonly array $resolvers
    ) {}

    /**
     * Builds the final ordered list of method arguments.
     *
     * @param object               $controller
     * @param string               $method
     * @param array<string, mixed> $routeParams
     *
     * @return array<int, mixed>
     *
     * @throws RuntimeException    if a parameter cannot be resolved
     * @throws ReflectionException
     */
    public function resolveArguments(
        object $controller,
        string $method,
        array $routeParams
    ): array {
        $signature = $controller::class . '::' . $method;

        self::$cache[$signature] ??= (new ReflectionMethod($controller, $method))->getParameters();

        return $this->resolveParameters(self::$cache[$signature], $signature, $routeParams);
    }

    /**
     * Builds the ordered argument list of a route closure, through the same
     * resolver chain as a controller method: by parameter name, never by the
     * position of the matched route parameters.
     *
     * @param array<string, mixed> $routeParams
     *
     * @return array<int, mixed>
     *
     * @throws RuntimeException if a parameter cannot be resolved
     */
    public function resolveClosureArguments(Closure $closure, array $routeParams): array
    {
        $function = new ReflectionFunction($closure);
        $scope = $function->getClosureScopeClass();
        $signature = ($scope instanceof ReflectionClass ? $scope->getName() . '::' : '') . $function->getName();

        return $this->resolveParameters($function->getParameters(), $signature, $routeParams);
    }

    /**
     * @param array<int, ReflectionParameter> $params
     * @param array<string, mixed>            $routeParams
     *
     * @return array<int, mixed>
     *
     * @throws RuntimeException if a parameter cannot be resolved
     */
    private function resolveParameters(array $params, string $signature, array $routeParams): array
    {
        $arguments = [];

        foreach ($params as $param) {
            $this->refuseValueResolverAttributes($param, $signature);

            if ($param->isVariadic() && array_key_exists($param->getName(), $routeParams)) {
                array_push($arguments, ...$this->variadicValues($param, $routeParams[$param->getName()]));

                continue;
            }

            foreach ($this->resolvers as $resolver) {
                if ($resolver->supports($param)) {
                    $arguments[] = $resolver->resolve($param, $routeParams);

                    continue 2;
                }
            }

            // No resolver handled it: its default value (e.g. $page = 1), or
            // null for a typed nullable parameter, as Symfony's DefaultValueResolver.
            $default = new DefaultValueResolver();

            if ($default->supports($param)) {
                $arguments[] = $default->resolve($param, $routeParams);

                continue;
            }

            // Critical failure: Controller expects an argument we cannot provide
            throw new RuntimeException(
                sprintf('Unable to resolve argument $%s in %s. Check your type hints or route parameters.', $param->getName(), $signature)
            );
        }

        return $arguments;
    }

    /**
     * The values of a variadic parameter whose name the route carries, as
     * Symfony's VariadicValueResolver spreads them: the route value must be an
     * array. A value of a variadic typed `int`, `float`, `bool` or `string` is
     * coerced as a single route value is (a value that cannot be coerced is a
     * 404).
     *
     * @return list<mixed>
     *
     * @throws InvalidArgumentException when the route value is not an array
     */
    private function variadicValues(ReflectionParameter $param, mixed $values): array
    {
        if (!\is_array($values)) {
            throw new InvalidArgumentException(sprintf(
                'The action argument "...$%1$s" is required to be an array, the route parameter "%1$s" contains a type of "%2$s" instead.',
                $param->getName(),
                get_debug_type($values),
            ));
        }

        $type = $param->getType();
        $values = array_values($values);

        if (!$type instanceof ReflectionNamedType || !$type->isBuiltin()) {
            return $values;
        }

        return array_map(
            static fn (mixed $value): mixed => RouteParameterResolver::coerce($param->getName(), $type, $value),
            $values,
        );
    }

    /**
     * Refuses a parameter that carries one of Symfony's value resolver
     * attributes (`#[MapQueryParameter]`, `#[MapQueryString]`,
     * `#[MapRequestPayload]`, `#[MapUploadedFile]`, `#[MapDateTime]`,
     * `#[MapEntity]`, `#[ValueResolver]` and the like): this kernel does not
     * run Symfony's value resolvers, so the attribute would be ignored.
     *
     * @throws LogicException when the parameter carries such an attribute
     */
    private function refuseValueResolverAttributes(ReflectionParameter $param, string $signature): void
    {
        foreach ($param->getAttributes() as $attribute) {
            $name = $attribute->getName();
            $short = substr((string) strrchr('\\' . $name, '\\'), 1);

            if (!is_a($name, ValueResolver::class, true) && (!str_starts_with($name, 'Symfony\\') || !str_starts_with($short, 'Map'))) {
                continue;
            }

            throw new LogicException(sprintf(
                'The #[%s] attribute on argument "$%s" of "%s()" is not supported: this kernel does not run Symfony value resolvers. Read the value from the Request, or use #[ValidatedDto] or a form request.',
                $short,
                $param->getName(),
                $signature,
            ));
        }
    }
}

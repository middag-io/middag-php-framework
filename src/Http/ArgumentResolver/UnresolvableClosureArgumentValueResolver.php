<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\ArgumentResolver;

use Closure;
use LogicException;
use ReflectionFunction;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Last resolver of the chain: explains why a closure route handler cannot get
 * a service.
 *
 * Services reach an action through the controller argument locator, which is
 * keyed by controller class and method. A closure (and a first-class callable
 * of a controller action) is not in it. Without this resolver Symfony answers
 * with a generic `RuntimeException`; here a closure argument typed with a class
 * or interface that no earlier resolver supplied (and that has no default and
 * is not nullable) throws a `LogicException` that names the type and the
 * argument and says to move the handler to a controller.
 *
 * A controller given as a class name or `[class, method]` is not handled here:
 * `NotTaggedControllerValueResolver` reports it.
 *
 * @internal
 */
final class UnresolvableClosureArgumentValueResolver implements ValueResolverInterface
{
    /**
     * @return list<never>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        $controller = $request->attributes->get('_controller');

        if (!$this->isClosureLike($controller)) {
            return [];
        }

        $type = $argument->getType();

        if ($argument->isVariadic() || $type === null || $argument->hasDefaultValue() || $argument->isNullable()) {
            return [];
        }

        if (!class_exists($type) && !interface_exists($type)) {
            return [];
        }

        throw new LogicException(sprintf('Cannot resolve argument $%s (type "%s") of %s: a closure cannot receive services. Move the handler to a controller class registered as a service (implement ControllerInterface or add #[AsController]) and type the service in its action.', $argument->getName(), $type, $this->describe($controller)));
    }

    private function isClosureLike(mixed $controller): bool
    {
        if (is_string($controller)) {
            return false;
        }

        return !(is_array($controller) && isset($controller[0]) && is_string($controller[0]));
    }

    private function describe(mixed $controller): string
    {
        if (!$controller instanceof Closure) {
            return 'a callable route handler';
        }

        $reflection = new ReflectionFunction($controller);
        $scope = $reflection->getClosureScopeClass();
        $where = $scope?->getName() !== null ? sprintf(' in "%s"', $scope->getName()) : '';

        return sprintf('the closure route handler defined%s at %s:%d', $where, basename((string) $reflection->getFileName()), $reflection->getStartLine());
    }
}

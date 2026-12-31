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

use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Resolves an argument typed with a class that is registered as an Inertia
 * entry point: a service tagged `middag.inertia_entry`.
 *
 * It reads a locator of those services and never the full container, so it
 * also works for closure route handlers. Only classes in the locator are
 * resolved; any other type is left to the next resolver.
 *
 * @internal
 */
final readonly class InertiaValueResolver implements ValueResolverInterface
{
    /** The tag that marks an Inertia entry service. */
    public const string TAG = 'middag.inertia_entry';

    public function __construct(
        private ContainerInterface $locator,
    ) {}

    /**
     * @return list<object>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        $type = $argument->getType();

        if ($argument->isVariadic() || $type === null || !$this->locator->has($type)) {
            return [];
        }

        return [$this->locator->get($type)];
    }
}

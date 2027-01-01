<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Container;

use LogicException;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\StartErrors;
use Middag\Framework\Runtime\Internal\RouteCollectionFactory;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Reads every route while the container is compiled, so a route that cannot work
 * stops the publication. The table is built at the first request, and one route
 * with an error was an error 500 in every page of the application.
 *
 * @internal
 */
final readonly class RouteTablePass implements CompilerPassInterface
{
    /** In `TYPE_BEFORE_OPTIMIZATION`, after `ControllerLocatorPass` (0) wrote the classes. */
    public const int PRIORITY = -4;

    public function __construct(private string $environment) {}

    public function process(ContainerBuilder $container): void
    {
        $errors = StartErrors::of($container);

        /** @var array<string, string> $classes */
        $classes = $container->getParameter(ControllerLocatorPass::CLASSES_PARAMETER);

        // One class at a time: the error of one does not hide the one of another.
        foreach (array_unique($classes) as $id => $class) {
            $errors->attempt(function () use ($container, $id, $class): void {
                foreach (RouteCollectionFactory::create($container, [$id => $class], $this->environment) as $name => $route) {
                    try {
                        $route->compile();
                    } catch (LogicException $logicException) {
                        throw new LogicException(sprintf('Route "%s" of %s: %s', $name, $class, $logicException->getMessage()), 0, $logicException);
                    }
                }
            });
        }

        $errors->settle();
    }
}

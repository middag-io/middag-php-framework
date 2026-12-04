<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Controller;

use LogicException;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;

/**
 * Controller resolver over the locator of controller services.
 *
 * Its container is not the full container: it is the `middag.controller_locator`
 * service locator that {@see ControllerLocatorPass} builds from every service
 * tagged `controller.service_arguments`. A controller class that is not in it
 * is refused with a `LogicException` that tells the developer to register it,
 * where Symfony's resolver would run `new $class()` and skip injection.
 *
 * @internal
 */
final class LocatorControllerResolver extends ContainerControllerResolver
{
    protected function instantiateController(string $class): object
    {
        $class = ltrim($class, '\\');

        if (!$this->container->has($class)) {
            throw new LogicException(sprintf('Controller "%s" is not registered as a service. Register it as a service tagged "controller.service_arguments": implement ControllerInterface, add #[AsController] or #[Route], or define it in the service configuration.', $class));
        }

        $controller = $this->container->get($class);

        if ($controller instanceof AbstractController) {
            $previous = $controller->setContainer($this->container);

            if (!$previous instanceof ContainerInterface) {
                throw new LogicException(sprintf('Controller "%s" has no container set. Did you forget to define it as a service subscriber?', $class));
            }

            $controller->setContainer($previous);
        }

        return $controller;
    }
}

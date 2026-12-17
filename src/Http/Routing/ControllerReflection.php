<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use LogicException;
use ReflectionClass;

/**
 * Reflect a routed controller, which reaches the kernel either as the instance
 * or as its class name.
 *
 * One place does the name check the attribute readers all need: a controller
 * named by a string that no class answers is a routing mistake, and it fails
 * here with the name it was given instead of with a ReflectionException raised
 * deeper in.
 *
 * @internal
 */
final class ControllerReflection
{
    private function __construct() {}

    /**
     * @return ReflectionClass<object>
     *
     * @throws LogicException when $controller names a class that does not exist
     */
    public static function of(object|string $controller): ReflectionClass
    {
        if (is_string($controller) && !class_exists($controller)) {
            throw new LogicException(sprintf('The controller "%s" is not a class the autoloader knows.', $controller));
        }

        return new ReflectionClass($controller);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module\Fixture\Composition;

use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module pass that tags a controller and a recurring command for the
 * framework's consumer passes.
 *
 * @internal
 */
final class TaggingPass implements CompilerPassInterface
{
    /**
     * @param class-string $controller
     * @param class-string $command
     */
    public function __construct(private readonly string $controller, private readonly string $command) {}

    public function process(ContainerBuilder $container): void
    {
        $container->register($this->controller, $this->controller)->addTag(ControllerLocatorPass::TAG);

        $attribute = (new ReflectionClass($this->command))->getAttributes(RecurringCommand::class)[0]->newInstance();
        $container->register($this->command, $this->command)->addResourceTag(RecurringCommandPass::TAG, get_object_vars($attribute));
    }
}

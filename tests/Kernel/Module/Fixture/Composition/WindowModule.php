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

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HourlyCommand;
use Middag\Framework\Tests\Http\Fixture\PlainActionController;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module whose tagging pass runs at the priority the test sets. Modules are
 * built with no constructor argument, so the priority is a static.
 *
 * @internal
 */
final class WindowModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'window';

    public static int $priority = 11;

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new TaggingPass(PlainActionController::class, HourlyCommand::class), PassConfig::TYPE_BEFORE_OPTIMIZATION, self::$priority);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ModularApp\Modules\Counted;

use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class CountedModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'counted';

    public static int $builds = 0;

    public function build(ContainerBuilder $container): void
    {
        ++self::$builds;
    }
}

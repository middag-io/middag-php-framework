<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\Modules;

use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module that requires the disabled module.
 *
 * @internal
 */
final class NeedsDisabledModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'needs-disabled';

    protected const REQUIRES = ['disabled'];

    public function build(ContainerBuilder $container): void
    {
        $container->setParameter('built.needs_disabled', true);
    }
}

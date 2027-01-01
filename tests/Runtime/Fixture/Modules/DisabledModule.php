<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\Modules;

use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class DisabledModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'disabled';

    protected const REQUIRES = [];

    public function isEnabled(): bool
    {
        return false;
    }

    public function whyDisabled(): string
    {
        return 'set reports.enabled to turn it on';
    }

    public function build(ContainerBuilder $container): void
    {
        $container->setParameter('built.disabled', true);
    }
}

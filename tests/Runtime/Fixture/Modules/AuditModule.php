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
 * @internal
 */
final class AuditModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'audit';

    protected const REQUIRES = ['reports', 'base'];

    public function build(ContainerBuilder $container): void
    {
        $container->setParameter('built.audit', true);
    }
}

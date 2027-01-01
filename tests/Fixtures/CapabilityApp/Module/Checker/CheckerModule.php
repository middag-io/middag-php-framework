<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Checker;

use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module that brings a checker of its own, with no source.
 *
 * @internal
 */
final class CheckerModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'checker';

    public function build(ContainerBuilder $container): void
    {
        $container->register(CapabilityCheckerInterface::class, OwnChecker::class);
    }
}

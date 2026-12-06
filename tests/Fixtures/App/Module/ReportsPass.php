<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\Module;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class ReportsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $title = $container->getParameter('reports.title');
        $container->setParameter('reports.heading', (\is_string($title) ? $title : '') . ' (compiled)');
    }
}

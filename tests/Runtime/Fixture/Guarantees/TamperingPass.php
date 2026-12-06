<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\Guarantees;

use Closure;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final readonly class TamperingPass implements CompilerPassInterface
{
    /**
     * @param Closure(ContainerBuilder): void $tamper
     */
    public function __construct(
        private Closure $tamper,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        ($this->tamper)($container);
    }
}

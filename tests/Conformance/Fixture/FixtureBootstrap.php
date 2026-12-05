<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Middag\Framework\Kernel\Contract\BootstrapInterface;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A neutral bootstrap for the kit: one platform binding and no project root.
 *
 * @internal
 */
final readonly class FixtureBootstrap implements BootstrapInterface
{
    public function configure(ContainerBuilder $builder): void
    {
        $builder->register('fixture.platform_binding', stdClass::class);
        $builder->setParameter('fixture.platform', $this->platform());
    }

    public function platform(): string
    {
        return 'fixture';
    }

    public function getProjectRoot(): string
    {
        return '';
    }

    public function getOptions(): array
    {
        return ['debug' => false];
    }
}

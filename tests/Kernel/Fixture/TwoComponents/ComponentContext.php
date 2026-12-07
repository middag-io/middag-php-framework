<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\TwoComponents;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;

/**
 * The component context of one component.
 *
 * @internal
 */
final readonly class ComponentContext implements HostComponentContextInterface
{
    public function __construct(private string $name) {}

    public function componentName(): string
    {
        return $this->name;
    }

    public function assetVersion(): string
    {
        return 'v-' . $this->name;
    }

    public function basePath(): ?string
    {
        return null;
    }
}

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

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;

/**
 * A neutral host component context for the kit.
 *
 * @internal
 */
final readonly class FixtureHostComponentContext implements HostComponentContextInterface
{
    public function __construct(
        private string $name = 'app',
        private string $version = '1.0.0',
        private ?string $path = null,
    ) {}

    public function componentName(): string
    {
        return $this->name;
    }

    public function assetVersion(): string
    {
        return $this->version;
    }

    public function basePath(): string
    {
        return $this->path ?? sys_get_temp_dir();
    }
}

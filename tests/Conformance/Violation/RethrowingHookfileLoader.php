<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;

/**
 * A loader that lets a broken hookfile break the boot.
 *
 * @internal
 */
final readonly class RethrowingHookfileLoader implements HookfileLoaderInterface
{
    public function __construct(private string $directory) {}

    public function discover(): array
    {
        return glob($this->directory . '/*.php') ?: [];
    }

    public function load(string $path): bool
    {
        require_once $path;

        return true;
    }
}

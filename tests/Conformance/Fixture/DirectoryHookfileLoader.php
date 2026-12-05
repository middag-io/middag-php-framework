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

use Middag\Framework\Kernel\Loader\HookfileLoader;

/**
 * A hookfile loader that discovers the `.php` files of one directory.
 *
 * @internal
 */
final class DirectoryHookfileLoader extends HookfileLoader
{
    public function __construct(private readonly string $directory)
    {
        parent::__construct();
    }

    protected function discoverPaths(): array
    {
        return glob($this->directory . '/*.php') ?: [];
    }
}

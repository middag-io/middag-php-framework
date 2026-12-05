<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Kernel\Conformance\HookfileLoaderConformanceTestCase;
use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use Middag\Framework\Kernel\Loader\HookfileLoader;
use Middag\Framework\Tests\Conformance\Fixture\DirectoryHookfileLoader;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The hookfile loader kit run against the framework's {@see HookfileLoader}
 * base with a directory discovery.
 *
 * @internal
 */
#[CoversNothing]
final class HookfileLoaderDefaultsTest extends HookfileLoaderConformanceTestCase
{
    protected function createLoader(string $directory): HookfileLoaderInterface
    {
        return new DirectoryHookfileLoader($directory);
    }
}

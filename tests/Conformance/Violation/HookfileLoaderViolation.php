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

use Middag\Framework\Kernel\Conformance\HookfileLoaderConformanceTestCase;
use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host loader that does not isolate a failing hookfile.
 *
 * @internal
 */
#[CoversNothing]
final class HookfileLoaderViolation extends HookfileLoaderConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aFileThatThrowsIsSuspendedAndNotRethrown', 'aGoodFileStillLoadsAfterABrokenOne'];
    }

    protected function createLoader(string $directory): HookfileLoaderInterface
    {
        return new RethrowingHookfileLoader($directory);
    }
}

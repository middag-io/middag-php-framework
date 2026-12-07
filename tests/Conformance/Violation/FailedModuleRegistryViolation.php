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

use Middag\Framework\Kernel\Conformance\FailedModuleRegistryConformanceTestCase;
use Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Throwable;

/**
 * A host registry that forgets every failure.
 *
 * @internal
 */
#[CoversNothing]
final class FailedModuleRegistryViolation extends FailedModuleRegistryConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aRegisteredSlugIsReportedAndNoOther', 'allKeysEachFailureBySlugWithTheDocumentedShape'];
    }

    protected function createRegistry(): FailedModuleRegistryInterface
    {
        return new class implements FailedModuleRegistryInterface {
            public function register(string $slug, Throwable $exception, string $distribution): void {}

            public function has(string $slug): bool
            {
                return false;
            }

            public function all(): array
            {
                return [];
            }
        };
    }
}

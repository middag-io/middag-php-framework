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

use Middag\Framework\Kernel\Conformance\LoaderFailurePolicyConformanceTestCase;
use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Throwable;

/**
 * A host policy that isolates every failure and never skips the module.
 *
 * @internal
 */
#[CoversNothing]
final class LoaderFailurePolicyViolation extends LoaderFailurePolicyConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['anIsolatedFailureReturnsTrueAndSkipsTheRestOfItsModule', 'theClassWhoseFailureWasIsolatedIsItselfSkipped', 'theSameModuleMetAgainInAnotherArtifactIsIsolatedOnceMore', 'aFailureThePolicyDoesNotIsolatePropagates'];
    }

    protected function createPolicy(): LoaderFailurePolicyInterface
    {
        return new class implements LoaderFailurePolicyInterface {
            public function shouldSkipClass(string $class): bool
            {
                return false;
            }

            public function isolateOrThrow(string $artifact, string $class, Throwable $throwable): bool
            {
                return true;
            }
        };
    }

    protected function classOfAnIsolatedModule(): string
    {
        return 'Acme\Modules\Billing\Invoice';
    }

    protected function otherClassOfTheIsolatedModule(): string
    {
        return 'Acme\Modules\Billing\Refund';
    }

    protected function classOfAnotherModule(): string
    {
        return 'Acme\Modules\Reports\Daily';
    }

    protected function classOfAPropagatedFailure(): string
    {
        return 'Acme\Modules\Kernel\Boot';
    }
}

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

use Middag\Framework\Kernel\Conformance\LoaderFailurePolicyConformanceTestCase;
use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use Middag\Framework\Tests\Conformance\Fixture\ForgetfulLoaderFailurePolicy;
use Middag\Framework\Tests\Conformance\Fixture\InMemoryFailedModuleRegistry;
use Middag\Framework\Tests\Conformance\Fixture\SlugLoaderFailurePolicy;
use Middag\Framework\Tests\Conformance\Fixture\WrappingLoaderFailurePolicy;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The propagation clause of the loader failure policy kit, proved in both
 * directions.
 *
 * A policy that propagates by throwing keeps the failure reachable: the same
 * throwable, or one that carries it down the `getPrevious()` chain. The
 * clause runs here against a policy that rethrows it as is, one that wraps it
 * once, one that wraps it twice, and one that drops it — and only the last
 * must fail, or the clause would be text.
 *
 * The wrong policy is not a `tests/Conformance/Violation` host, because
 * {@see KitDetectsViolationsTest} requires exactly one deliberately wrong
 * host per kit class, and `LoaderFailurePolicyViolation` is that one. It
 * breaks this clause too, by isolating every failure; what it cannot show is
 * a policy that propagates and still fails the clause.
 *
 * @internal
 */
#[CoversClass(LoaderFailurePolicyConformanceTestCase::class)]
final class LoaderFailurePolicyRethrowTest extends TestCase
{
    #[Test]
    public function aPolicyThatRethrowsTheFailureItWasGivenPassesTheClause(): void
    {
        $this->runClauseAgainst($this->referencePolicy());

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aPolicyThatWrapsTheFailureAsItsCausePassesTheClause(): void
    {
        $this->runClauseAgainst(new WrappingLoaderFailurePolicy($this->referencePolicy()));

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aCauseFurtherDownTheChainStillPassesTheClause(): void
    {
        $this->runClauseAgainst(new WrappingLoaderFailurePolicy($this->referencePolicy(), 3));

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aPolicyThatDropsTheFailureFailsTheClause(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('neither is the failure it was given nor carries it as a cause');

        $this->runClauseAgainst(new ForgetfulLoaderFailurePolicy($this->referencePolicy()));
    }

    private function referencePolicy(): SlugLoaderFailurePolicy
    {
        return new SlugLoaderFailurePolicy(
            new InMemoryFailedModuleRegistry(),
            ['billing' => 'premium', 'reports' => 'premium', 'kernel' => 'core'],
            ['premium'],
        );
    }

    /**
     * Run the kit's propagation clause against one policy, outside a PHPUnit
     * run of its own: the kit class is abstract and its clauses are final, so
     * an anonymous host supplies the policy and the classes it judges.
     */
    private function runClauseAgainst(LoaderFailurePolicyInterface $policy): void
    {
        $host = new class('aFailureThePolicyDoesNotIsolatePropagates') extends LoaderFailurePolicyConformanceTestCase {
            public ?LoaderFailurePolicyInterface $policy = null;

            protected function createPolicy(): LoaderFailurePolicyInterface
            {
                \assert($this->policy instanceof LoaderFailurePolicyInterface);

                return $this->policy;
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
        };

        $host->policy = $policy;
        $host->aFailureThePolicyDoesNotIsolatePropagates();
    }
}

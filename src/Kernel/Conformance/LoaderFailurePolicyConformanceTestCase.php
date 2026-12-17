<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The loader failure policy conformance kit (FW-024): every host whose
 * service loader isolates module failures through a
 * {@see LoaderFailurePolicyInterface} extends this class and supplies a
 * policy of a fresh boot cycle and the classes it judges.
 *
 * It asserts the contract a loader relies on: before any failure no class is
 * skipped; a failure the policy isolates returns true and then skips the class
 * that failed and the other classes of the same module, never those of another
 * module; meeting the same module again, in another artifact, is isolated once
 * more and spreads to no other module; and a failure the policy does not
 * isolate propagates, by returning false or by throwing.
 *
 * @api
 */
abstract class LoaderFailurePolicyConformanceTestCase extends TestCase
{
    #[Test]
    final public function noClassIsSkippedBeforeAFailure(): void
    {
        $policy = $this->createPolicy();

        foreach ([$this->classOfAnIsolatedModule(), $this->otherClassOfTheIsolatedModule(), $this->classOfAnotherModule()] as $class) {
            $this->assertFalse($policy->shouldSkipClass($class), $class);
        }
    }

    #[Test]
    final public function anIsolatedFailureReturnsTrueAndSkipsTheRestOfItsModule(): void
    {
        $policy = $this->createPolicy();

        $this->assertTrue($policy->isolateOrThrow('services', $this->classOfAnIsolatedModule(), new RuntimeException('boom')));

        $this->assertTrue($policy->shouldSkipClass($this->otherClassOfTheIsolatedModule()), 'another class of the failed module is still loaded');
        $this->assertFalse($policy->shouldSkipClass($this->classOfAnotherModule()), 'a class of another module is skipped');
    }

    #[Test]
    final public function theClassWhoseFailureWasIsolatedIsItselfSkipped(): void
    {
        $policy = $this->createPolicy();
        $class = $this->classOfAnIsolatedModule();

        $this->assertTrue($policy->isolateOrThrow('services', $class, new RuntimeException('boom')));

        $this->assertTrue($policy->shouldSkipClass($class), 'the class whose failure was isolated is offered to the loader again');
    }

    #[Test]
    final public function theSameModuleMetAgainInAnotherArtifactIsIsolatedOnceMore(): void
    {
        $policy = $this->createPolicy();

        $this->assertTrue($policy->isolateOrThrow('services', $this->classOfAnIsolatedModule(), new RuntimeException('boom')));
        $this->assertTrue($policy->isolateOrThrow('hooks', $this->otherClassOfTheIsolatedModule(), new RuntimeException('boom again')), 'a second failure of a module already isolated was not isolated');

        $this->assertTrue($policy->shouldSkipClass($this->otherClassOfTheIsolatedModule()), 'the module stopped being skipped after a second failure');
        $this->assertFalse($policy->shouldSkipClass($this->classOfAnotherModule()), 'a repeated failure of one module spread to another');
    }

    #[Test]
    final public function aFailureThePolicyDoesNotIsolatePropagates(): void
    {
        $class = $this->classOfAPropagatedFailure();

        if (null === $class) {
            $this->addToAssertionCount(1);

            return;
        }

        $policy = $this->createPolicy();
        $failure = new RuntimeException('boom');

        try {
            $isolated = $policy->isolateOrThrow('services', $class, $failure);
        } catch (Throwable) {
            $isolated = false;
        }

        $this->assertFalse($isolated, 'a failure the policy does not isolate was reported as isolated');
    }

    /**
     * A policy of a fresh boot cycle, with no failure recorded. Each call
     * returns a new one.
     */
    abstract protected function createPolicy(): LoaderFailurePolicyInterface;

    /**
     * A class of a module whose failure the policy isolates.
     */
    abstract protected function classOfAnIsolatedModule(): string;

    /**
     * Another class of the same module as {@see self::classOfAnIsolatedModule()}.
     */
    abstract protected function otherClassOfTheIsolatedModule(): string;

    /**
     * A class of another module.
     */
    abstract protected function classOfAnotherModule(): string;

    /**
     * A class whose failure the policy does not isolate (a core module, say),
     * or null when the host isolates every failure.
     */
    abstract protected function classOfAPropagatedFailure(): ?string;
}

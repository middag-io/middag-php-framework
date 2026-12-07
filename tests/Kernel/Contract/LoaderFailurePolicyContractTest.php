<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Contract;

use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use Middag\Framework\Tests\Kernel\Contract\Fixture\InMemoryFailedModuleRegistry;
use Middag\Framework\Tests\Kernel\Contract\Fixture\SlugLoaderFailurePolicy;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The contract of `LoaderFailurePolicyInterface` on a host-like policy: an
 * isolated failure returns true and makes the module's other classes skipped;
 * a failure the policy does not isolate is rethrown as the same Throwable. The
 * host implementation and its own tests are the main proof (API-STABILITY).
 *
 * @internal
 */
#[CoversNothing]
final class LoaderFailurePolicyContractTest extends TestCase
{
    #[Test]
    public function anIsolatedFailureReturnsTrueAndSkipsTheRestOfTheModule(): void
    {
        $policy = $this->policy('premium');

        self::assertFalse($policy->shouldSkipClass('Acme\Modules\Billing\Invoice'));
        self::assertTrue($policy->isolateOrThrow('services', 'Acme\Modules\Billing\Invoice', new RuntimeException('boom')));
        self::assertTrue($policy->shouldSkipClass('Acme\Modules\Billing\Refund'));
        self::assertFalse($policy->shouldSkipClass('Acme\Modules\Reports\Daily'), 'another module is not skipped');
    }

    #[Test]
    public function aFailureThePolicyDoesNotIsolateIsRethrownUnchanged(): void
    {
        $policy = $this->policy('core');
        $thrown = new RuntimeException('boom');

        try {
            $policy->isolateOrThrow('services', 'Acme\Modules\Billing\Invoice', $thrown);
            self::fail('The failure was isolated.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($thrown, $runtimeException);
        }

        self::assertFalse($policy->shouldSkipClass('Acme\Modules\Billing\Refund'), 'a rethrown failure marks nothing');
    }

    private function policy(string $distribution): LoaderFailurePolicyInterface
    {
        return new SlugLoaderFailurePolicy(new InMemoryFailedModuleRegistry(), ['premium'], $distribution);
    }
}

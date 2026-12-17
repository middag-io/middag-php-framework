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
use Middag\Framework\Tests\Conformance\Fixture\InMemoryFailedModuleRegistry;
use Middag\Framework\Tests\Conformance\Fixture\SlugLoaderFailurePolicy;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The loader failure policy kit run against the open-source reference policy,
 * a distribution-tier policy as a host binds one; no production implementation
 * ships, and the proprietary core's host policy extends the same kit in its
 * own suite.
 *
 * @internal
 */
#[CoversClass(LoaderFailurePolicyConformanceTestCase::class)]
final class LoaderFailurePolicyDefaultsTest extends LoaderFailurePolicyConformanceTestCase
{
    protected function createPolicy(): LoaderFailurePolicyInterface
    {
        return new SlugLoaderFailurePolicy(new InMemoryFailedModuleRegistry(), ['billing' => 'premium', 'reports' => 'premium', 'kernel' => 'core'], ['premium']);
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

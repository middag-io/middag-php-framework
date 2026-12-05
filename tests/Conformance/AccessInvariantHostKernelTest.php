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

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\Conformance\AccessInvariantConformanceTestCase;
use Middag\Framework\Tests\Conformance\HostKernel\CountingHostKernel;
use Middag\Framework\Tests\Conformance\HostKernel\GateSkippingKernelHost;
use Middag\Framework\Tests\Http\Support\StatelessProbeVerifier;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The access kit run against a kernel the host composes through
 * `createKernel()`: every clause passes and every drive goes through that
 * kernel, and a host kernel that leaves the gate out fails the order clauses.
 *
 * @internal
 */
#[CoversNothing]
final class AccessInvariantHostKernelTest extends AccessInvariantConformanceTestCase
{
    use StandaloneAccessPorts;

    /** @var list<CountingHostKernel> */
    private array $kernels = [];

    #[Test]
    public function theOrderClausesDriveTheKernelTheHostComposed(): void
    {
        $this->actAsUser(1, ['known.capability']);
        $this->theGateDecidesFirstThenMiddlewareThenArgumentsThenTheAction();

        self::assertCount(1, $this->kernels);
        self::assertSame(1, $this->kernels[0]->handled);
    }

    #[Test]
    #[DataProvider('orderClauses')]
    public function aHostKernelWithoutTheGateFailsTheClause(string $clause): void
    {
        $host = new GateSkippingKernelHost($clause);

        $this->expectException(AssertionFailedError::class);
        $host->{$clause}();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orderClauses(): iterable
    {
        foreach (['nothingRunsBeforeLoginIsDecided', 'nothingRunsBeforeTheCapabilityIsDecided', 'csrfIsDecidedAfterLoginAndAfterTheCapability'] as $clause) {
            yield $clause => [$clause];
        }
    }

    protected function hostCsrfVerifier(): StatelessProbeVerifier
    {
        return new StatelessProbeVerifier(false);
    }

    protected function createKernel(AccessGate $gate, AuthenticatorInterface $authenticator, callable $middleware, ValueResolverInterface $resolver): HttpKernelInterface
    {
        return $this->kernels[] = new CountingHostKernel($gate, $authenticator, $middleware, $resolver);
    }
}

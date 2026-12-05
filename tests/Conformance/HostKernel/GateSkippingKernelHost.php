<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\HostKernel;

use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\Conformance\AccessInvariantConformanceTestCase;
use Middag\Framework\Tests\Conformance\StandaloneAccessPorts;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A host whose own kernel runs middleware, resolver and action without the
 * access listener. Not a test class of its own: AccessInvariantHostKernelTest
 * calls its clauses and expects them to fail.
 *
 * @internal
 */
#[CoversNothing]
final class GateSkippingKernelHost extends AccessInvariantConformanceTestCase
{
    use StandaloneAccessPorts;

    /** @param non-empty-string $name the clause to run */
    public function __construct(string $name)
    {
        parent::__construct($name);
    }

    protected function createKernel(AccessGate $gate, callable $middleware, ValueResolverInterface $resolver): HttpKernelInterface
    {
        return new CountingHostKernel($gate, $this->authenticator(), $middleware, $resolver, false);
    }
}

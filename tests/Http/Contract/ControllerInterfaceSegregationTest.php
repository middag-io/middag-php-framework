<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Contract;

use Middag\Framework\Http\Contract\ContainerAwareInterface;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Contract\RequestHandlingInterface;
use Middag\Framework\Http\Controller\AbstractController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface as PsrContainer;
use ReflectionClass;
use ReflectionMethod;

/**
 * ControllerInterface is the union of two segregated role interfaces
 * (container wiring and the request lifecycle) and carries no access flag and
 * no access role: access is declared with `#[Auth]` and decided by the gate. An
 * adapter may adopt a single role without the request lifecycle.
 *
 * @internal
 */
// Reflection over interfaces, which have no executable line. `#[CoversClass]`
// on an interface makes PHPUnit warn that it "is not a valid target for code
// coverage", and `failOnWarning` turns the coverage job red with every test
// passing. Covering nothing is the truth here, so the attribute is written by
// hand now that `php_unit_test_class_requires_covers` no longer injects it.
#[CoversNothing]
final class ControllerInterfaceSegregationTest extends TestCase
{
    #[Test]
    public function controllerInterfaceComposesTheTwoRoles(): void
    {
        $reflection = new ReflectionClass(ControllerInterface::class);

        self::assertTrue($reflection->implementsInterface(ContainerAwareInterface::class));
        self::assertTrue($reflection->implementsInterface(RequestHandlingInterface::class));
        self::assertSame(
            [ContainerAwareInterface::class, RequestHandlingInterface::class],
            array_keys($reflection->getInterfaces()),
        );
    }

    #[Test]
    public function controllerInterfaceHasNoAccessFlags(): void
    {
        $reflection = new ReflectionClass(ControllerInterface::class);
        $methods = array_map(
            static fn (ReflectionMethod $m): string => $m->getName(),
            $reflection->getMethods(),
        );
        sort($methods);

        self::assertSame(
            ['handle', 'setContainer', 'setRequest'],
            $methods,
            'no setRequireLogin(), setRequireCapabilities() or preHandle(): the gate decides access',
        );

        foreach (['AuthorizationAwareInterface', 'CapabilityRequirementAwareInterface', 'PublicRouteAwareInterface'] as $role) {
            self::assertFalse(interface_exists('Middag\Framework\Http\Contract\\' . $role), $role . ' is gone');
        }

        // The concrete base still satisfies the full contract.
        self::assertInstanceOf(ControllerInterface::class, $this->fullController());
    }

    #[Test]
    public function anAdapterMayAdoptASingleRoleWithoutTheLifecycle(): void
    {
        // A collaborator that only needs container wiring — e.g. a host REST
        // controller whose dispatch is the host's, not the kernel's handle().
        $containerOnly = new class implements ContainerAwareInterface {
            public ?PsrContainer $container = null;

            public function setContainer(PsrContainer $container): ?PsrContainer
            {
                $previous = $this->container;
                $this->container = $container;

                return $previous;
            }
        };

        self::assertInstanceOf(ContainerAwareInterface::class, $containerOnly);
        self::assertNotInstanceOf(RequestHandlingInterface::class, $containerOnly);
        self::assertNotInstanceOf(ControllerInterface::class, $containerOnly);
    }

    private function fullController(): ControllerInterface
    {
        return new class extends AbstractController {
            public function handle(): void {}
        };
    }
}

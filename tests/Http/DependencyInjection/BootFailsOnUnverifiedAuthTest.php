<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\DependencyInjection;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Tests\Http\Fixture\RoutedGuardedController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A kernel built with `#[Auth]` on an action and no authenticator does not
 * boot: the error names the route and the class, and the action.
 *
 * @internal
 */
#[CoversClass(AccessConfigurationPass::class)]
final class BootFailsOnUnverifiedAuthTest extends TestCase
{
    #[Test]
    public function theBootThrowsAndNamesTheRouteAndTheClass(): void
    {
        $harness = KernelHarness::create()
            ->controller(RoutedGuardedController::class)
            ->withAccessBootCheck();

        try {
            $harness->build();
            self::fail('The kernel must not boot: #[Auth] is declared and no authenticator is bound.');
        } catch (LogicException $logicException) {
            $message = $logicException->getMessage();

            self::assertStringContainsString('secret_area', $message, 'the route');
            self::assertStringContainsString(RoutedGuardedController::class . '::secret()', $message, 'the class and the action');
            self::assertStringContainsString('AuthenticatorInterface', $message, 'the missing port');
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aKernelWithTheAuthenticatorAndCheckerBoots(): void
    {
        $harness = KernelHarness::create()
            ->controller(RoutedGuardedController::class)
            ->withAccessBootCheck()
            ->service(AuthenticatorInterface::class, new StubAuthenticator(true))
            ->service(CapabilityCheckerInterface::class, new StubCapabilityChecker());

        $harness->build();
    }
}

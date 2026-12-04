<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Tests\Http\Fixture\AccessMatrixController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every pair of authenticator, declaration and caller answers the status the
 * access default fixes: 4 declarations x 3 callers x with and without an
 * authenticator, 24 rows, through the real kernel.
 *
 * The rows without an authenticator are built without the boot check: the boot
 * check refuses a declared login that no authenticator can decide (see
 * BootFailsOnUnverifiedAuthTest), so the runtime answer, a 401 that never
 * grants, is reachable only without it.
 *
 * @internal
 */
#[CoversClass(AccessGate::class)]
#[CoversClass(RouteAccessListener::class)]
final class AccessDefaultMatrixTest extends TestCase
{
    private const string ANONYMOUS = 'anonymous';

    private const string AUTHENTICATED = 'authenticated without the capability';

    private const string GRANTED = 'authenticated with the capability';

    #[Test]
    #[DataProvider('rows')]
    public function everyRowOfTheMatrixAnswersItsStatus(bool $authenticatorBound, string $action, string $caller, int $status): void
    {
        $harness = KernelHarness::create()
            ->controller(AccessMatrixController::class)
            ->route($action, '/' . $action, [AccessMatrixController::class, $action]);

        if ($authenticatorBound) {
            $harness->service(AuthenticatorInterface::class, new StubAuthenticator(self::ANONYMOUS !== $caller));
        } else {
            $harness->withoutAccessBootCheck();
        }

        // The host binds its checker either way; it grants the capability to the last caller only.
        $harness->service(CapabilityCheckerInterface::class, new StubCapabilityChecker(self::GRANTED === $caller ? ['site:manage'] : []));

        $response = $harness->handle((new ServerRequest('GET', '/' . $action))->withHeader('Accept', 'application/json'));

        self::assertSame($status, $response->getStatusCode(), sprintf('%s authenticator, %s, %s', $authenticatorBound ? 'with an' : 'without an', $action, $caller));
    }

    /**
     * @return iterable<string, array{bool, string, string, int}>
     */
    public static function rows(): iterable
    {
        // With an authenticator the default is "login required".
        $with = [
            'undeclared' => [self::ANONYMOUS => 401, self::AUTHENTICATED => 200, self::GRANTED => 200],
            'login' => [self::ANONYMOUS => 401, self::AUTHENTICATED => 200, self::GRANTED => 200],
            'optOut' => [self::ANONYMOUS => 200, self::AUTHENTICATED => 200, self::GRANTED => 200],
            'capability' => [self::ANONYMOUS => 401, self::AUTHENTICATED => 403, self::GRANTED => 200],
        ];

        // Without one the default is "public", and a declared login is a 401 for everybody.
        $without = [
            'undeclared' => [self::ANONYMOUS => 200, self::AUTHENTICATED => 200, self::GRANTED => 200],
            'login' => [self::ANONYMOUS => 401, self::AUTHENTICATED => 401, self::GRANTED => 401],
            'optOut' => [self::ANONYMOUS => 200, self::AUTHENTICATED => 200, self::GRANTED => 200],
            'capability' => [self::ANONYMOUS => 401, self::AUTHENTICATED => 401, self::GRANTED => 401],
        ];

        foreach ([true => $with, false => $without] as $bound => $actions) {
            foreach ($actions as $action => $callers) {
                foreach ($callers as $caller => $status) {
                    yield sprintf('%s authenticator, %s, %s', $bound ? 'with' : 'without', $action, $caller) => [(bool) $bound, $action, $caller, $status];
                }
            }
        }
    }
}

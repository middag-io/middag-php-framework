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

use LogicException;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\Request;

/**
 * The one function that decides access: login, then capability, then CSRF. The
 * first check that fails ends the decision, and no missing or failing port grants.
 *
 * @internal
 */
#[CoversClass(AccessGate::class)]
final class AccessGateTest extends TestCase
{
    #[Test]
    public function loginThenCapability(): void
    {
        $checker = new StubCapabilityChecker(['a:view']);
        $requirements = $this->declared('a:view', 'b:edit');

        // Not logged in: login is refused before the checker is asked.
        $gate = new AccessGate(new StubAuthenticator(false), $checker, AccessDefault::RequireLogin);
        self::assertSame(AccessOutcome::LoginRequired, $gate->decide($requirements, Request::create('/')));
        self::assertSame([], $checker->asked);

        // Logged in: every requirement is asked, in order, and the first refusal ends it.
        $gate = new AccessGate(new StubAuthenticator(true), $checker, AccessDefault::RequireLogin);
        self::assertSame(AccessOutcome::CapabilityDenied, $gate->decide($requirements, Request::create('/')));
        self::assertSame(['a:view', 'b:edit'], $checker->asked);

        // Every requirement granted: the request is granted.
        $gate = new AccessGate(new StubAuthenticator(true), new StubCapabilityChecker(), AccessDefault::RequireLogin);
        self::assertSame(AccessOutcome::Granted, $gate->decide($requirements, Request::create('/')));
    }

    #[Test]
    public function anAnonymousCallerGetsLoginRequiredBeforeAnyOtherCheck(): void
    {
        $checker = new StubCapabilityChecker();
        $gate = new AccessGate(new StubAuthenticator(false), $checker, AccessDefault::RequireLogin);

        self::assertSame(AccessOutcome::LoginRequired, $gate->decide($this->declared('a:view'), Request::create('/', 'POST')));
        self::assertSame(AccessOutcome::LoginRequired, $gate->decide(AccessRequirements::undeclared('middag'), Request::create('/')));
        self::assertSame([], $checker->asked, 'the capability checker is never reached by an anonymous caller');
    }

    #[Test]
    public function aMissingCheckerDenies(): void
    {
        $gate = new AccessGate(new StubAuthenticator(true), null, AccessDefault::RequireLogin);

        self::assertSame(AccessOutcome::CapabilityDenied, $gate->decide($this->declared('a:view'), Request::create('/')));
    }

    #[Test]
    public function aThrowingCheckerDenies(): void
    {
        $checker = new class implements CapabilityCheckerInterface {
            public function isGranted(CapabilityRequirement $requirement): bool
            {
                throw new RuntimeException('host failed');
            }
        };
        $gate = new AccessGate(new StubAuthenticator(true), $checker, AccessDefault::RequireLogin);

        self::assertSame(AccessOutcome::CapabilityDenied, $gate->decide($this->declared('a:view'), Request::create('/')));
    }

    #[Test]
    public function aThrowingAuthenticatorRefuses(): void
    {
        $authenticator = $this->authenticatorThatThrows();
        $gate = new AccessGate($authenticator, new StubCapabilityChecker(), AccessDefault::RequireLogin);

        self::assertSame(AccessOutcome::LoginRequired, $gate->decide($this->declared('a:view'), Request::create('/')));
    }

    #[Test]
    public function aMissingAuthenticatorNeverGrantsADeclaredLogin(): void
    {
        $gate = new AccessGate(null, new StubCapabilityChecker(), AccessDefault::Public);

        self::assertSame(AccessOutcome::LoginRequired, $gate->decide($this->declared(), Request::create('/')));
    }

    #[Test]
    #[DataProvider('theDefaultOnlyDecidesWhatNothingDeclared')]
    public function theDefaultDecidesOnlyWhatNothingDeclared(AccessDefault $default, bool $loggedIn, AccessSource $source, AccessOutcome $expected): void
    {
        $requirements = AccessSource::OptOut === $source ? AccessRequirements::optOut('middag') : AccessRequirements::undeclared('middag');
        // The default agrees with the authenticator: Public means none is bound.
        $gate = new AccessGate(AccessDefault::Public === $default ? null : new StubAuthenticator($loggedIn), null, $default);

        self::assertSame($expected, $gate->decide($requirements, Request::create('/')));
    }

    /**
     * @return iterable<string, array{AccessDefault, bool, AccessSource, AccessOutcome}>
     */
    public static function theDefaultOnlyDecidesWhatNothingDeclared(): iterable
    {
        yield 'undeclared, require login, anonymous' => [AccessDefault::RequireLogin, false, AccessSource::Undeclared, AccessOutcome::LoginRequired];

        yield 'undeclared, require login, logged in' => [AccessDefault::RequireLogin, true, AccessSource::Undeclared, AccessOutcome::Granted];

        yield 'undeclared, public, anonymous' => [AccessDefault::Public, false, AccessSource::Undeclared, AccessOutcome::Granted];

        yield 'opt-out, require login, anonymous' => [AccessDefault::RequireLogin, false, AccessSource::OptOut, AccessOutcome::Granted];
    }

    #[Test]
    public function everyRequirementGoesToTheCheckerAndAllMustPass(): void
    {
        $checker = new StubCapabilityChecker(['a', 'b']);
        $gate = new AccessGate(new StubAuthenticator(true), $checker, AccessDefault::RequireLogin);

        self::assertSame(AccessOutcome::Granted, $gate->decide($this->declared('a', 'b'), Request::create('/')));
        self::assertSame(['a', 'b'], $checker->asked, 'each requirement is asked of the checker');

        $checker = new StubCapabilityChecker(['a']);
        $gate = new AccessGate(new StubAuthenticator(true), $checker, AccessDefault::RequireLogin);

        self::assertSame(AccessOutcome::CapabilityDenied, $gate->decide($this->declared('a', 'b'), Request::create('/')), 'one refused requirement refuses the route');
    }

    #[Test]
    public function aDisagreeingPairIsRefusedAtConstruction(): void
    {
        try {
            new AccessGate(new StubAuthenticator(true), null, AccessDefault::Public);
            self::fail('Public with an authenticator must be refused: every route without #[Auth] would stay open.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('Public', $logicException->getMessage());
        }

        try {
            new AccessGate(null, null, AccessDefault::RequireLogin);
            self::fail('RequireLogin without an authenticator must be refused.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('RequireLogin', $logicException->getMessage());
        }

        // The two pairs that agree are built.
        self::assertTrue((new AccessGate(new StubAuthenticator(true), null, AccessDefault::RequireLogin))->hasAuthenticator());
        self::assertFalse((new AccessGate(null, null, AccessDefault::Public))->hasAuthenticator());
    }

    #[Test]
    public function loginThenCapabilityThenCsrf(): void
    {
        $verifier = new StubCsrfVerifier(false);
        $post = Request::create('/', 'POST');
        $requirements = $this->declared('a:view');

        // Not logged in: login is refused before the checker or the verifier is asked.
        $checker = new StubCapabilityChecker([]);
        $gate = new AccessGate(new StubAuthenticator(false), $checker, AccessDefault::RequireLogin, null, $verifier);
        self::assertSame(AccessOutcome::LoginRequired, $gate->decide($requirements, $post));

        // Logged in without the capability: denied before the verifier is asked.
        $gate = new AccessGate(new StubAuthenticator(true), $checker, AccessDefault::RequireLogin, null, $verifier);
        self::assertSame(AccessOutcome::CapabilityDenied, $gate->decide($requirements, $post));
        self::assertSame([], $verifier->checked, 'the verifier is not asked while login or a capability fails');

        // Login and capability pass: the verifier decides.
        $gate = new AccessGate(new StubAuthenticator(true), new StubCapabilityChecker(), AccessDefault::RequireLogin, null, $verifier);
        self::assertSame(AccessOutcome::CsrfRejected, $gate->decide($requirements, $post));
        self::assertSame(['middag'], $verifier->checked);

        $gate = new AccessGate(new StubAuthenticator(true), new StubCapabilityChecker(), AccessDefault::RequireLogin, null, new StubCsrfVerifier(true));
        self::assertSame(AccessOutcome::Granted, $gate->decide($requirements, $post));
    }

    #[Test]
    public function csrfUsesTheTokenIdOfTheRoute(): void
    {
        $verifier = new StubCsrfVerifier(true);
        $gate = new AccessGate(new StubAuthenticator(true), new StubCapabilityChecker(), AccessDefault::RequireLogin, null, $verifier);

        $gate->decide($this->declared('a:view')->withCsrf(false, 'delete_user'), Request::create('/', 'POST'));
        $gate->decide(AccessRequirements::undeclared('middag'), Request::create('/', 'POST'));

        self::assertSame(['delete_user', 'middag'], $verifier->checked);
    }

    #[Test]
    public function csrfStillAppliesToARouteThatIsPublicByOptOut(): void
    {
        $post = Request::create('/hook', 'POST');
        $gate = new AccessGate(new StubAuthenticator(false), null, AccessDefault::RequireLogin, null, new StubCsrfVerifier(false));

        self::assertSame(AccessOutcome::CsrfRejected, $gate->decide(AccessRequirements::optOut('middag'), $post), 'public does not mean exempt');
        self::assertSame(AccessOutcome::Granted, $gate->decide(AccessRequirements::optOut('middag')->withCsrf(true, 'middag'), $post), 'only #[Csrf(disabled: true)] exempts');
        self::assertSame(AccessOutcome::Granted, $gate->decide(AccessRequirements::optOut('middag'), Request::create('/hook', 'GET')), 'a safe request needs no token');
    }

    #[Test]
    public function aMissingVerifierWithAnAuthenticatorRejectsUnsafeMethods(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $gate = new AccessGate(new StubAuthenticator(true), new StubCapabilityChecker(), AccessDefault::RequireLogin, $logger);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            self::assertSame(AccessOutcome::CsrfRejected, $gate->decide(AccessRequirements::undeclared('middag'), Request::create('/', $method)), $method);
        }

        self::assertSame(['critical', 'critical', 'critical', 'critical'], $logger->levels);
        self::assertSame(AccessOutcome::Granted, $gate->decide(AccessRequirements::undeclared('middag'), Request::create('/', 'GET')), 'a safe method still passes');
        self::assertSame(AccessOutcome::Granted, $gate->decide(AccessRequirements::undeclared('middag')->withCsrf(true, 'middag'), Request::create('/', 'POST')), 'an opted-out route too');
    }

    #[Test]
    public function aThrowingVerifierRefuses(): void
    {
        $verifier = new class implements CsrfTokenVerifierInterface {
            public function getToken(Request $request, string $tokenId): string
            {
                throw new RuntimeException('down');
            }

            public function isRequestValid(Request $request, string $tokenId): bool
            {
                throw new RuntimeException('down');
            }
        };
        $gate = new AccessGate(new StubAuthenticator(true), new StubCapabilityChecker(), AccessDefault::RequireLogin, null, $verifier);

        self::assertSame(AccessOutcome::CsrfRejected, $gate->decide(AccessRequirements::undeclared('middag'), Request::create('/', 'POST')));
    }

    #[Test]
    public function csrfAppliesWithAnAuthenticatorOrASession(): void
    {
        self::assertTrue(AccessGate::csrfApplies(true, false));
        self::assertTrue(AccessGate::csrfApplies(false, true));
        self::assertTrue(AccessGate::csrfApplies(true, true));
        self::assertFalse(AccessGate::csrfApplies(false, false));

        $post = Request::create('/', 'POST');
        $verifier = new StubCsrfVerifier(false);

        $withAuthenticator = new AccessGate(new StubAuthenticator(true), null, AccessDefault::RequireLogin, null, $verifier);
        $withSession = new AccessGate(null, null, AccessDefault::Public, null, $verifier, true);
        $neither = new AccessGate(null, null, AccessDefault::Public, null, $verifier);

        self::assertTrue($withAuthenticator->appliesCsrf());
        self::assertTrue($withSession->appliesCsrf());
        self::assertFalse($neither->appliesCsrf());

        self::assertSame(AccessOutcome::CsrfRejected, $withAuthenticator->decide(AccessRequirements::undeclared('middag'), $post));
        self::assertSame(AccessOutcome::CsrfRejected, $withSession->decide(AccessRequirements::undeclared('middag'), $post), 'a session alone is enough');
        self::assertSame(AccessOutcome::Granted, $neither->decide(AccessRequirements::undeclared('middag'), $post), 'no authenticator and no session: no CSRF step');
    }

    private function declared(string ...$keys): AccessRequirements
    {
        return new AccessRequirements(true, array_map(CapabilityRequirement::from(...), $keys), AccessSource::Declared, false, 'middag');
    }

    private function authenticatorThatThrows(): AuthenticatorInterface
    {
        return new class implements AuthenticatorInterface {
            public function login(int|string $userId, array $attributes = []): void {}

            public function logout(): void {}

            public function endAllSessions(int|string $userId, bool $keepCurrent = false): void {}

            public function check(): bool
            {
                throw new RuntimeException('session store down');
            }

            public function id(): int|string|null
            {
                return null;
            }

            public function user(): ?array
            {
                return null;
            }

            public function loginPath(): string
            {
                return '/login';
            }
        };
    }
}

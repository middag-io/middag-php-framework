<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use Middag\Framework\Http\Security\AccessGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Only the access gate decides access with the authenticator, the capability
 * checker and the CSRF verifier. Two rules, neither of which depends on how the code is written:
 *
 * - **A closed list of files may name the ports.** A file under `src/` that
 *   mentions `AuthenticatorInterface`, `CapabilityCheckerInterface`,
 *   `CsrfTokenVerifierInterface` or one of the standalone implementations of the
 *   first two (an import, a class-string, a type, in any
 *   spelling) and is not on the list fails. A new file joins the list by review.
 * - **No other file calls the deciding methods by name.** Outside the gate, the
 *   standalone checker (which answers from the authenticator it is built on) and
 *   the conformance kit, no `->check(`, `->isGranted(` or `->isRequestValid(` appears under `src/`.
 *
 * A second place that decides would be a second order of checks.
 *
 * The scan reads the tokens of each file, comments and string literals left out.
 *
 * @internal
 */
final class AccessDecisionSingleSourceTest extends TestCase
{
    /**
     * Every file allowed to name the ports: the two contracts, the gate and its
     * callers that bind or hand the ports over, the standalone implementations
     * and what reads the authenticator's identity (the log, which decides nothing), the conformance kit, and the
     * standalone composition, which binds the ports and decides nothing.
     */
    private const array MAY_NAME_THE_PORTS = [
        'Http/Auth/ActingUser.php',
        'Http/Auth/SessionAuthenticator.php',
        'Http/Auth/SessionCapabilityChecker.php',
        'Http/Auth/SessionUserContextResolver.php',
        'Http/Contract/AuthenticatorInterface.php',
        'Http/Contract/CapabilityCheckerInterface.php',
        'Http/DependencyInjection/AccessConfigurationPass.php',
        // Reads the login path only; the gate decides for it.
        'Http/EventListener/MaintenanceListener.php',
        'Http/EventListener/RouteAccessListener.php',
        'Http/HttpKernelFactory.php',
        'Http/Security/AccessGate.php',
        'Http/Security/Conformance/AccessConformanceFixture.php',
        'Http/Security/Conformance/AccessConformanceTestCase.php',
        'Http/Security/Conformance/UnknownCapabilityDeniesConformanceTestCase.php',
        'Runtime/Internal/StandaloneBootstrap.php',
        'Runtime/Internal/StandaloneUserContextResolver.php',
        'Runtime/StandaloneApp.php',
    ];

    /**
     * Files that call the deciding methods: the gate, the standalone checker
     * (it answers a capability from the state of the authenticator it is built
     * on, and only the gate asks it) and the conformance kit, which asserts the
     * state of the host's own port and decides no request.
     */
    private const array MAY_CALL_THE_DECIDING_METHODS = [
        'Http/Auth/SessionCapabilityChecker.php',
        'Http/Security/AccessGate.php',
    ];

    /**
     * Files allowed to name the CSRF verifier port: the gate that asks it, the
     * listener that hands its token out, the composition that binds it, and the
     * pass that gives it to the gate, and the standalone guarantees pass that
     * checks it is still bound. The verifier implementations and the
     * conformance kits (`src/**\/Conformance/`) are on top of that.
     */
    private const array MAY_NAME_THE_CSRF_VERIFIER = [
        'Http/DependencyInjection/AccessConfigurationPass.php',
        'Http/DependencyInjection/CsrfServices.php',
        'Http/HttpKernelFactory.php',
        'Http/Security/AbstractCsrfTokenVerifier.php',
        'Http/Security/AccessGate.php',
        'Http/Security/CsrfTokenShareListener.php',
        'Http/Security/CsrfTokenVerifierInterface.php',
        'Http/Security/SymfonyCsrfTokenVerifier.php',
        'Runtime/Container/GuaranteesPass.php',
    ];

    private const string CSRF_PORT_TOKEN = '/(?<![\w])CsrfTokenVerifierInterface(?![\w])/';

    private const string PORT_TOKEN = '/(?<![\w])(?:AuthenticatorInterface|CapabilityCheckerInterface|SessionAuthenticator|SessionCapabilityChecker)(?![\w])/';

    private const string DECIDING_CALL = '/->\s*(?:check|isGranted|isRequestValid)\s*\(/';

    #[Test]
    public function onlyTheListedFilesNameThePorts(): void
    {
        $offenders = [];

        foreach ($this->sources() as $relative => $code) {
            if (1 === preg_match(self::PORT_TOKEN, $code) && !in_array($relative, self::MAY_NAME_THE_PORTS, true)) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, 'a file that names the authenticator or the capability checker must be on the list, or go through AccessGate');
    }

    #[Test]
    public function onlyTheListedFilesNameTheCsrfVerifierPort(): void
    {
        $offenders = [];

        foreach ($this->sources() as $relative => $code) {
            if (1 !== preg_match(self::CSRF_PORT_TOKEN, $code)) {
                continue;
            }

            if (in_array($relative, self::MAY_NAME_THE_CSRF_VERIFIER, true) || str_contains($relative, 'Conformance/')) {
                continue;
            }

            $offenders[] = $relative;
        }

        self::assertSame([], $offenders, 'a file that names CsrfTokenVerifierInterface must be on the list, or go through AccessGate');
    }

    #[Test]
    public function onlyTheGateTheStandaloneCheckerAndTheKitCallTheDecidingMethods(): void
    {
        $offenders = [];

        foreach ($this->sources() as $relative => $code) {
            if (1 !== preg_match(self::DECIDING_CALL, $code)) {
                continue;
            }

            if (in_array($relative, self::MAY_CALL_THE_DECIDING_METHODS, true) || str_starts_with($relative, 'Http/Security/Conformance/')) {
                continue;
            }

            $offenders[] = $relative;
        }

        self::assertSame([], $offenders, 'only AccessGate decides access with ->check(), ->isGranted() and ->isRequestValid()');
    }

    #[Test]
    public function theListsPointAtFilesThatExist(): void
    {
        $root = dirname(__DIR__, 2) . '/src/';

        foreach ([...self::MAY_NAME_THE_PORTS, ...self::MAY_NAME_THE_CSRF_VERIFIER, ...self::MAY_CALL_THE_DECIDING_METHODS] as $relative) {
            self::assertFileExists($root . $relative);
        }

        self::assertSame('AccessGate', (new ReflectionClass(AccessGate::class))->getShortName());
    }

    #[Test]
    #[DataProvider('provideSecondSources')]
    public function theScansSeeASecondSourceInAnyForm(string $source): void
    {
        $code = $this->withoutCommentsAndStrings($source);

        self::assertTrue(
            1 === preg_match(self::PORT_TOKEN, $code) || 1 === preg_match(self::CSRF_PORT_TOKEN, $code) || 1 === preg_match(self::DECIDING_CALL, $code),
            'a second source of the decision is flagged by one of the rules',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSecondSources(): iterable
    {
        yield 'union type' => ['<?php final class X { public function __construct(private AuthenticatorInterface|null $a) {} }'];

        yield 'alias import' => ['<?php use Middag\Framework\Http\Contract\AuthenticatorInterface as Authn; final class X {}'];

        yield 'concrete type' => ['<?php final class X { public function __construct(private SessionAuthenticator $a) {} }'];

        yield 'container lookup' => ['<?php final class X { public function f($c): bool { return $c->get(AuthenticatorInterface::class)->check(); } }'];

        yield 'intersection type' => ['<?php final class X { public function __construct(private CapabilityCheckerInterface&\Countable $a) {} }'];

        yield 'csrf verifier port' => ['<?php final class X { public function __construct(private CsrfTokenVerifierInterface $v) {} }'];

        yield 'untyped csrf call' => ['<?php final class X { public function f($v, $r): bool { return $v->isRequestValid($r, \'middag\'); } }'];

        yield 'untyped call' => ['<?php final class X { public function f($a): bool { $x = $a; return $x?->isGranted(1); } }'];
    }

    /**
     * @return iterable<string, string>
     */
    private function sources(): iterable
    {
        $root = dirname(__DIR__, 2) . '/src';

        self::assertDirectoryExists($root);

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            yield substr($file->getPathname(), strlen($root) + 1) => $this->withoutCommentsAndStrings((string) file_get_contents($file->getPathname()));
        }
    }

    private function withoutCommentsAndStrings(string $code): string
    {
        $out = '';

        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true)) {
                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use Middag\Framework\Http\Security\AccessGate;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Only the access gate calls the authenticator and the capability checker to
 * decide access: no other class under `src/` calls `check()` on a variable typed
 * as `AuthenticatorInterface`, or `isGranted()` on one typed as
 * `CapabilityCheckerInterface`. A second place that decides would be a second
 * order of checks.
 *
 * The scan reads the tokens of each file: it finds the variables, properties
 * and promoted constructor parameters declared with the port type, then looks
 * for a call of the deciding method on any of them.
 *
 * @internal
 */
#[CoversNothing]
final class AccessDecisionSingleSourceTest extends TestCase
{
    /**
     * Port implementations that answer a capability from the state of the
     * authenticator they are built on. They are the checker, not a second place
     * that decides access: the gate still asks them, and only it.
     */
    private const array PORT_IMPLEMENTATIONS = [
        'Http/Auth/SessionCapabilityChecker.php',
    ];

    #[Test]
    public function onlyTheGateCallsTheAuthenticatorAndTheCapabilityChecker(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $gate = 'Http/Security/AccessGate.php';
        $offenders = [];

        self::assertFileExists($root . '/' . $gate);
        self::assertSame('AccessGate', (new ReflectionClass(AccessGate::class))->getShortName());

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);

            // The conformance kit asserts the state of the host's own port (it
            // tests the authenticator, it decides no request), so it is out of
            // the scan as the port implementations are.
            if ($relative === $gate || in_array($relative, self::PORT_IMPLEMENTATIONS, true) || str_starts_with($relative, 'Http/Security/Conformance/')) {
                continue;
            }

            $code = $this->withoutCommentsAndStrings((string) file_get_contents($file->getPathname()));

            foreach ([['AuthenticatorInterface', 'check'], ['CapabilityCheckerInterface', 'isGranted']] as [$type, $method]) {
                foreach ($this->variablesTypedAs($code, $type) as $variable) {
                    $call = '/\$(?:this\s*->\s*)?' . preg_quote($variable, '/') . '\s*\??->\s*' . $method . '\s*\(/';

                    if (1 === preg_match($call, $code)) {
                        $offenders[] = $relative . ' calls ' . $type . '::' . $method . '() on $' . $variable;
                    }
                }
            }
        }

        self::assertSame([], $offenders, 'only AccessGate decides access with the authenticator and the capability checker');
    }

    #[Test]
    public function theScanSeesACallItShouldFlag(): void
    {
        $code = $this->withoutCommentsAndStrings('<?php final class X { public function __construct(private ?AuthenticatorInterface $auth) {} public function f(): bool { return $this->auth?->check(); } }');

        self::assertSame(['auth'], $this->variablesTypedAs($code, 'AuthenticatorInterface'));
        self::assertMatchesRegularExpression('/\$(?:this\s*->\s*)?auth\s*\??->\s*check\s*\(/', $code);
    }

    /**
     * @return list<string>
     */
    private function variablesTypedAs(string $code, string $type): array
    {
        preg_match_all('/(?<![\w\\\])(?:\\\?[\w\\\]*\\\)?' . $type . '\s+(?:\.\.\.)?\$(\w+)/', $code, $matches);

        return array_values(array_unique($matches[1]));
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

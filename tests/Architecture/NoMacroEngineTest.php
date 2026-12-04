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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The framework ships no shortcode or macro engine (FW-009): no type declared
 * in `src/` is named for one, no function call or hook registration uses a
 * shortcode or macro name, and no composer dependency provides one. The scan
 * reads PHP tokens, so a comment or a docblock that mentions a shortcode is not
 * a finding.
 *
 * @internal
 */
#[CoversNothing]
final class NoMacroEngineTest extends TestCase
{
    private const string PATTERN = '/shortcode|macro/i';

    #[Test]
    public function noTypeCallOrHookRegistrationInSrcIsAShortcodeOrMacroEngine(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $scanned = 0;
        $offenders = [];

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            ++$scanned;
            $tokens = token_get_all((string) file_get_contents($path), TOKEN_PARSE);
            $relative = substr($path, strlen($src) + 1);

            foreach ($tokens as $index => $token) {
                if (!is_array($token)) {
                    continue;
                }

                // A declared type, a called or declared function or method, an imported or referenced name.
                if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && 1 === preg_match(self::PATTERN, $token[1])) {
                    $offenders[] = sprintf('%s:%d %s', $relative, $token[2], $token[1]);
                }

                // A hook registered by name: add_shortcode('x', ...), Foo::macro('x', ...).
                if (T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match(self::PATTERN, $token[1]) && $this->followsACall($tokens, $index)) {
                    $offenders[] = sprintf('%s:%d %s', $relative, $token[2], $token[1]);
                }
            }
        }

        self::assertGreaterThan(0, $scanned, 'no source file found: the scan is broken');
        self::assertSame([], $offenders, "Shortcode or macro engine code in src/:\n" . implode("\n", $offenders));
    }

    #[Test]
    public function noComposerDependencyProvidesAShortcodeOrMacroEngine(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        $declared = array_keys(array_merge((array) ($composer['require'] ?? []), (array) ($composer['require-dev'] ?? [])));

        self::assertNotSame([], $declared);
        self::assertSame([], array_values(array_filter($declared, static fn (string $package): bool => 1 === preg_match(self::PATTERN, $package))));
    }

    /**
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function followsACall(array $tokens, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            $previous = $tokens[$i];

            if (is_array($previous) && T_WHITESPACE === $previous[0]) {
                continue;
            }

            return '(' === $previous || ',' === $previous;
        }

        return false;
    }
}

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The Symfony token manager is never built with the constructor defaults, and
 * the storage that opens a session with the PHP defaults is never used
 * (FW-021). Two rules over `src/`, read from the tokens of each file with
 * comments and string literals left out:
 *
 * - every `new CsrfTokenManager(...)` passes all three arguments (generator,
 *   storage, namespace);
 * - `NativeSessionTokenStorage`, `SessionTokenStorage` (which reads a request
 *   stack) and `SameOriginCsrfTokenManager` are named nowhere.
 *
 * @internal
 */
#[CoversNothing]
final class CsrfNoDefaultsTest extends TestCase
{
    private const string MANAGER_CALL = '/\bnew\s+\\\?(?:[A-Za-z_][\w]*\\\)*CsrfTokenManager\s*\(/';

    private const string FORBIDDEN = '/(?<![\w])(?:NativeSessionTokenStorage|SessionTokenStorage|SameOriginCsrfTokenManager)(?![\w])/';

    #[Test]
    public function everyTokenManagerIsBuiltWithAllThreeArguments(): void
    {
        $offenders = [];
        $found = 0;

        foreach ($this->sources() as $relative => $code) {
            foreach ($this->argumentCounts($code) as $count) {
                ++$found;

                if (3 !== $count) {
                    $offenders[] = $relative . ' passes ' . $count . ' argument(s)';
                }
            }
        }

        self::assertGreaterThan(0, $found, 'the factory builds the manager, so the scan must see at least one');
        self::assertSame([], $offenders, 'new CsrfTokenManager() takes the generator, the storage and the namespace, never the defaults');
    }

    #[Test]
    public function noDefaultSessionStorageOrOriginManagerIsNamed(): void
    {
        $offenders = [];

        foreach ($this->sources() as $relative => $code) {
            if (1 === preg_match(self::FORBIDDEN, $code)) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders);
    }

    #[Test]
    #[DataProvider('provideConstructions')]
    public function theScanCountsTheArgumentsInAnySpelling(string $source, array $expected): void
    {
        self::assertSame($expected, $this->argumentCounts($this->withoutCommentsAndStrings($source)));
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function provideConstructions(): iterable
    {
        yield 'no arguments' => ['<?php $m = new CsrfTokenManager();', [0]];

        yield 'one argument' => ['<?php $m = new \Symfony\Component\Security\Csrf\CsrfTokenManager(new G());', [1]];

        yield 'two arguments' => ['<?php $m = new CsrfTokenManager(new G(), $storage);', [2]];

        yield 'three arguments' => ['<?php $m = new CsrfTokenManager(new G(256), $storage, static fn (): string => $r->isSecure() ? "a" : "");', [3]];

        yield 'three with a trailing comma' => ['<?php $m = new CsrfTokenManager($a, $b, $c,);', [3]];

        yield 'nested calls and arrays do not count' => ['<?php $m = new CsrfTokenManager(f(1, 2), [1, 2, 3], g(h(1, 2)));', [3]];

        yield 'a comment or a string is not a construction' => ['<?php // new CsrfTokenManager()' . "\n" . '$s = "new CsrfTokenManager()";', []];
    }

    /**
     * @return list<int>
     */
    private function argumentCounts(string $code): array
    {
        $counts = [];

        if (false === preg_match_all(self::MANAGER_CALL, $code, $matches, PREG_OFFSET_CAPTURE)) {
            return $counts;
        }

        foreach ($matches[0] as [$text, $offset]) {
            $start = $offset + strlen($text);
            $depth = 1;
            $arguments = 0;
            $hasContent = false;
            $length = strlen($code);

            for ($i = $start; $i < $length && $depth > 0; ++$i) {
                $char = $code[$i];

                if ('(' === $char || '[' === $char || '{' === $char) {
                    ++$depth;
                    $hasContent = true;
                } elseif (')' === $char || ']' === $char || '}' === $char) {
                    --$depth;
                } elseif (',' === $char && 1 === $depth) {
                    ++$arguments;
                    $hasContent = false;
                } elseif (!ctype_space($char)) {
                    $hasContent = true;
                }
            }

            $counts[] = $arguments + ($hasContent ? 1 : 0);
        }

        return $counts;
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

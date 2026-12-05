<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds every static mutable state point under a directory.
 *
 * A `static` token is state when the next significant tokens, after optional
 * type tokens (`?`, `|`, `&`, names, `array`, visibility, `readonly`), are a
 * variable. That covers static properties of classes and traits and
 * function-static variables, and skips `static function`, `static fn`,
 * `static::`, `new static` and a `static` return type.
 *
 * A key is the path under the scanned directory without `.php`, then
 * `::$name` for a property or `::method()::$name` for a function-static
 * variable.
 *
 * @internal
 */
final class StaticSurfaceScanner
{
    private const array TYPE_TOKENS = [
        T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE,
        T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY, T_VAR, T_NS_SEPARATOR,
    ];

    /**
     * @return array<string, string> key => file
     */
    public static function scan(string $root): array
    {
        $points = [];
        $root = rtrim($root, '/');

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $path = $file->getPathname();
            $base = substr($path, \strlen($root) + 1, -4);

            foreach (self::scanSource((string) file_get_contents($path)) as $member) {
                $points[$base . '::' . $member] = $path;
            }
        }

        ksort($points);

        return $points;
    }

    /**
     * @return list<string> members (`$name` or `method()::$name`)
     */
    public static function scanSource(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        $members = [];
        $function = null;
        $functionDepth = null;
        $depth = 0;
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if ('{' === $token || (\is_array($token) && \in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;

                continue;
            }

            if ('}' === $token) {
                --$depth;

                if (null !== $functionDepth && $depth < $functionDepth) {
                    $function = null;
                    $functionDepth = null;
                }

                continue;
            }

            if (!\is_array($token)) {
                continue;
            }

            if (T_FUNCTION === $token[0] && null === $function) {
                $name = $tokens[$i + 1] ?? null;

                if ('&' === $name) {
                    $name = $tokens[$i + 2] ?? null;
                }

                if (\is_array($name) && T_STRING === $name[0]) {
                    // The body opens at the next "{" before a ";" (abstract has none).
                    for ($j = $i + 1; $j < $count; ++$j) {
                        if (';' === $tokens[$j]) {
                            break;
                        }

                        if ('{' === $tokens[$j]) {
                            $function = $name[1];
                            $functionDepth = $depth + 1;

                            break;
                        }
                    }
                }

                continue;
            }

            if (T_STATIC !== $token[0]) {
                continue;
            }

            for ($j = $i + 1; $j < $count; ++$j) {
                $next = $tokens[$j];

                if (\in_array($next, ['?', '|', '&'], true)
                    || (\is_array($next) && (\in_array($next[0], self::TYPE_TOKENS, true) || T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG === $next[0] || T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG === $next[0]))) {
                    continue;
                }

                if (\is_array($next) && T_VARIABLE === $next[0]) {
                    $members[] = null !== $function ? $function . '()::' . $next[1] : $next[1];

                    // A property list (`static $a = [], $b;`) declares more
                    // points: a ',' outside the brackets of a default starts
                    // the next name.
                    $nesting = 0;

                    for ($k = $j + 1; $k < $count && !(0 === $nesting && ';' === $tokens[$k]); ++$k) {
                        if (\in_array($tokens[$k], ['(', '[', '{'], true)) {
                            ++$nesting;
                        } elseif (\in_array($tokens[$k], [')', ']', '}'], true)) {
                            --$nesting;
                        } elseif (0 === $nesting && ',' === $tokens[$k] && \is_array($tokens[$k + 1] ?? null) && T_VARIABLE === $tokens[$k + 1][0]) {
                            $members[] = null !== $function ? $function . '()::' . $tokens[$k + 1][1] : $tokens[$k + 1][1];
                        }
                    }
                }

                break;
            }
        }

        return $members;
    }
}

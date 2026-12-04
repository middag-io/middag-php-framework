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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The framework decides access with its own gate: no class under `src/` uses
 * the Symfony security firewall or reads `#[IsGranted]`.
 *
 * @internal
 */
#[CoversNothing]
final class NoSymfonyFirewallTest extends TestCase
{
    #[Test]
    public function noClassOfTheFrameworkUsesTheSecurityHttpFirewall(): void
    {
        $offenders = [];

        foreach ($this->sources() as $path => $code) {
            if (1 === preg_match('/\bSymfony\\\Component\\\Security\\\Http\\\Firewall\b|\bIsGranted\b/', $code)) {
                $offenders[] = substr($path, strlen(dirname(__DIR__, 3)) + 1);
            }
        }

        self::assertSame([], $offenders, 'the gate is the one place that decides access');
    }

    /**
     * @return iterable<string, string>
     */
    private function sources(): iterable
    {
        $src = dirname(__DIR__, 3) . '/src';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            yield $file->getPathname() => $code;
        }
    }
}

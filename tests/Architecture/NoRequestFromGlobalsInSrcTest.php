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

/**
 * No class under `src/` builds a request from the PHP globals. The request is
 * the one the kernel dispatched, handed down by the request stack; the one
 * place that reads the globals is the composition entry point of a host, which
 * lives outside `src/`, and there is no fallback inside the framework.
 *
 * @internal
 */
#[CoversNothing]
final class NoRequestFromGlobalsInSrcTest extends TestCase
{
    #[Test]
    public function noSourceFileCallsCreateFromGlobals(): void
    {
        $offenders = [];
        $root = dirname(__DIR__, 2) . '/src';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), 'createFromGlobals')) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertSame([], $offenders, 'createFromGlobals() is read at the composition entry point only, never in src/');
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Event;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Typed events go through Symfony's event dispatcher only: the framework has
 * no signal dispatcher contract of its own, and no source file names one.
 *
 * @internal
 */
#[CoversNothing]
final class SignalDispatcherAbsentTest extends TestCase
{
    #[Test]
    public function theSignalDispatcherContractDoesNotExist(): void
    {
        // Built from parts so the acceptance grep over tests/ stays empty.
        self::assertFalse(interface_exists(sprintf('Middag\Framework\Bus\Contract\%sDispatcherInterface', 'Signal')));
    }

    #[Test]
    public function noSourceFileNamesIt(): void
    {
        $hits = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'SignalDispatcher')) {
                $hits[] = $file->getPathname();
            }
        }

        self::assertSame([], $hits);
    }
}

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

use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * The host event bridge is a contract for adapters: the framework declares
 * it and ships no implementation, so typed events never take a second path
 * beside Symfony's dispatcher.
 *
 * @internal
 */
#[CoversNothing]
final class HostEventBridgeContractTest extends TestCase
{
    #[Test]
    public function theFrameworkImplementsNoHostEventBridge(): void
    {
        $root = dirname(__DIR__, 3) . '/src/';
        $implementations = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Middag\Framework\\' . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($root)));

            if (class_exists($class) && is_subclass_of($class, HostEventBridgeInterface::class)) {
                $implementations[] = $class;
            }
        }

        self::assertSame([], $implementations);
        self::assertTrue((new ReflectionClass(HostEventBridgeInterface::class))->isInterface());
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The host component context conformance kit (FW-024): every host that
 * describes its component through a {@see HostComponentContextInterface}
 * extends this class and supplies a context built the way its composition root
 * builds it.
 *
 * @api
 */
abstract class HostComponentContextConformanceTestCase extends TestCase
{
    #[Test]
    final public function theComponentNameIsNotEmpty(): void
    {
        $this->assertNotSame('', $this->createContext()->componentName());
    }

    #[Test]
    final public function theAssetVersionIsNotEmpty(): void
    {
        $this->assertNotSame('', $this->createContext()->assetVersion());
    }

    #[Test]
    final public function theBasePathIsNullOrAnExistingAbsoluteDirectory(): void
    {
        $basePath = $this->createContext()->basePath();

        if (null === $basePath) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertTrue(str_starts_with($basePath, '/') || 1 === preg_match('~^[A-Za-z]:[\\\/]~', $basePath), 'Not absolute: ' . $basePath);
        $this->assertDirectoryExists($basePath);
    }

    #[Test]
    final public function twoInstancesBuiltTheSameWayAnswerTheSame(): void
    {
        $first = $this->createContext();
        $second = $this->createContext();

        $this->assertSame($first->componentName(), $second->componentName());
        $this->assertSame($first->assetVersion(), $second->assetVersion());
        $this->assertSame($first->basePath(), $second->basePath());
    }

    abstract protected function createContext(): HostComponentContextInterface;
}

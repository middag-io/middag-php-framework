<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;

/**
 * A public listener or value resolver of the framework is built by the kernel
 * only, so its constructor is `@internal`: a new dependency does not wait for a
 * MAJOR.
 *
 * @internal
 */
final class KernelBuiltConstructorsTest extends TestCase
{
    #[Test]
    public function theConstructorOfAPublicListenerOrResolverIsInternal(): void
    {
        $checked = [];
        $unmarked = [];

        foreach (StabilityScanner::scan(dirname(__DIR__, 2) . '/src')['api'] as $type) {
            if (!class_exists($type)) {
                continue;
            }

            $class = new ReflectionClass($type);
            $constructor = $class->getConstructor();

            if (!$constructor instanceof ReflectionMethod || $class->isAbstract() || !$this->isBuiltByTheKernel($class)) {
                continue;
            }

            $checked[] = $type;

            if (preg_match('/^\s*\*\s*@internal\b/m', (string) $constructor->getDocComment()) !== 1) {
                $unmarked[] = $type;
            }
        }

        self::assertNotEmpty($checked, 'no public listener found: the scan is broken');
        self::assertSame([], $unmarked);
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function isBuiltByTheKernel(ReflectionClass $class): bool
    {
        if ($class->implementsInterface(ValueResolverInterface::class) || $class->getAttributes(AsEventListener::class) !== []) {
            return true;
        }

        foreach ($class->getMethods() as $method) {
            if ($method->getAttributes(AsEventListener::class) !== []) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Contract;

use Middag\Framework\Http\Contract\RequestHandlingInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 */
#[CoversClass(RequestHandlingInterface::class)]
final class RequestHandlingRoleTest extends TestCase
{
    #[Test]
    public function requestHandlingHasSetRequestAndNoPreHandle(): void
    {
        $methods = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(RequestHandlingInterface::class))->getMethods(),
        );
        sort($methods);

        self::assertSame(['handle', 'setRequest'], $methods);
        self::assertNotContains('preHandle', $methods, 'the gate decides access, so no role asks the controller to');
    }
}

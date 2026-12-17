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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 */
// Reflection over interfaces, which have no executable line. `#[CoversClass]`
// on an interface makes PHPUnit warn that it "is not a valid target for code
// coverage", and `failOnWarning` turns the coverage job red with every test
// passing. Covering nothing is the truth here, so the attribute is written by
// hand now that `php_unit_test_class_requires_covers` no longer injects it.
#[CoversNothing]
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

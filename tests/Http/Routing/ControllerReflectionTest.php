<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use LogicException;
use Middag\Framework\Http\Routing\ControllerReflection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(ControllerReflection::class)]
final class ControllerReflectionTest extends TestCase
{
    public function testItReflectsAControllerInstance(): void
    {
        self::assertSame(stdClass::class, ControllerReflection::of(new stdClass())->getName());
    }

    public function testItReflectsAControllerNamedByItsClass(): void
    {
        self::assertSame(stdClass::class, ControllerReflection::of(stdClass::class)->getName());
    }

    public function testItRefusesANameNoClassAnswers(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The controller "Middag\Framework\Tests\Absent" is not a class the autoloader knows.');

        ControllerReflection::of('Middag\Framework\Tests\Absent');
    }
}

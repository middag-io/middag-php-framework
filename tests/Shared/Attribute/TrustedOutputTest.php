<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Shared\Attribute;

use Attribute;
use Middag\Framework\Shared\Attribute\TrustedOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * `#[TrustedOutput]` is a marker: final and readonly, with no arguments, on a
 * class, a function or a method, and not repeatable (FW-009).
 *
 * @internal
 */
#[CoversClass(TrustedOutput::class)]
final class TrustedOutputTest extends TestCase
{
    #[Test]
    public function itIsAFinalReadonlyClassWithNoArguments(): void
    {
        $reflection = new ReflectionClass(TrustedOutput::class);

        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertNull($reflection->getConstructor(), 'a marker takes no arguments');
        self::assertSame([], $reflection->getProperties(), 'a marker carries no state');
    }

    #[Test]
    public function itTargetsAClassAFunctionAndAMethodAndIsNotRepeatable(): void
    {
        $attributes = (new ReflectionClass(TrustedOutput::class))->getAttributes(Attribute::class);

        self::assertCount(1, $attributes);

        $flags = $attributes[0]->newInstance()->flags;

        self::assertSame(Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD, $flags & Attribute::TARGET_ALL);
        self::assertSame(0, $flags & Attribute::IS_REPEATABLE, 'not repeatable');
    }
}

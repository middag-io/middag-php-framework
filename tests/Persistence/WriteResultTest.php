<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use InvalidArgumentException;
use Middag\Framework\Persistence\WriteResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WriteResult::class)]
final class WriteResultTest extends TestCase
{
    #[Test]
    public function saysHowManyRowsChangedAndTheNewId(): void
    {
        $created = new WriteResult(1, 42);

        $this->assertSame(1, $created->changed);
        $this->assertSame(42, $created->newId);
        $this->assertTrue($created->changedAny());

        $nothing = new WriteResult(0);

        $this->assertNull($nothing->newId);
        $this->assertFalse($nothing->changedAny());
    }

    #[Test]
    public function aNegativeCountIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new WriteResult(-1);
    }
}

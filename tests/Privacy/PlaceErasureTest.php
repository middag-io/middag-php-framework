<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy;

use BackedEnum;
use InvalidArgumentException;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\Framework\Tests\Privacy\Fixture\KeepReason;
use Middag\Framework\Tests\Privacy\Fixture\NumberedReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a place answers after an erasure: numbers, and a code for what stays.
 *
 * @internal
 */
#[CoversClass(PlaceErasure::class)]
final class PlaceErasureTest extends TestCase
{
    #[Test]
    public function whatIsKeptIsCountedByItsReason(): void
    {
        $erasure = PlaceErasure::of(erased: 2, anonymized: 1);
        $kept = $erasure->withKept(KeepReason::Contract, 3)->withKept(KeepReason::Contract);

        $this->assertSame([], $erasure->kept, 'withKept() gives a new answer.');
        $this->assertSame(['contract' => 4], $kept->kept);
        $this->assertSame([2, 1], [$kept->erased, $kept->anonymized]);
        $this->assertFalse($kept->nothingToErase());
    }

    #[Test]
    public function nothingToEraseIsAnAnswerAndMayStillKeep(): void
    {
        $this->assertTrue(PlaceErasure::nothing()->nothingToErase());
        $this->assertTrue(PlaceErasure::nothing()->withKept(KeepReason::Contract)->nothingToErase());
        $this->assertSame([], PlaceErasure::nothing()->withKept(KeepReason::Contract, 0)->kept);
        $this->assertFalse(PlaceErasure::of(anonymized: 1)->nothingToErase());
    }

    #[Test]
    public function whatIsDetachedIsWorkDoneAndWhatEndsByItselfIsNot(): void
    {
        $erasure = PlaceErasure::of(detached: 2)->withExpiring(7)->withKept(KeepReason::Contract)->withExpiring(7, 2)->withExpiring(30)->withExpiring(1, 0);

        $this->assertSame(2, $erasure->detached);
        $this->assertSame([7 => 3, 30 => 1], $erasure->expiring);
        $this->assertSame(['contract' => 1], $erasure->kept);
        $this->assertFalse($erasure->nothingToErase());
        $this->assertTrue(PlaceErasure::nothing()->withExpiring(7)->nothingToErase());
        $this->assertSame('{"erased":0,"anonymized":0,"kept":[],"detached":0,"expiring":{"1":1}}', json_encode(PlaceErasure::nothing()->withExpiring(1)));
    }

    #[Test]
    #[DataProvider('reasonsThatAreNotCodes')]
    public function aReasonThatIsNotACodeIsRefused(BackedEnum $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason::class . '::' . $reason->name);

        PlaceErasure::nothing()->withKept($reason);
    }

    /**
     * @return iterable<string, array{BackedEnum}>
     */
    public static function reasonsThatAreNotCodes(): iterable
    {
        yield 'free text' => [KeepReason::FreeText];

        yield 'number' => [NumberedReason::First];
    }

    #[Test]
    public function aNegativeNumberIsRefused(): void
    {
        $refused = 0;

        foreach ([
            static fn (): PlaceErasure => PlaceErasure::of(erased: -1),
            static fn (): PlaceErasure => PlaceErasure::of(anonymized: -1),
            static fn (): PlaceErasure => PlaceErasure::of(detached: -1),
            static fn (): PlaceErasure => PlaceErasure::nothing()->withExpiring(0),
            static fn (): PlaceErasure => PlaceErasure::nothing()->withExpiring(7, -1),
            static fn (): PlaceErasure => PlaceErasure::nothing()->withKept(KeepReason::Contract, -1),
        ] as $call) {
            try {
                $call();
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }

        $this->assertSame(6, $refused);
    }
}

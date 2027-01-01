<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Context;

use InvalidArgumentException;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\Context\Impersonation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(Impersonation::class)]
#[CoversClass(FirstDispatchStamp::class)]
final class ImpersonationTest extends TestCase
{
    #[Test]
    public function carriesWhoActsAndTheLimitAsIdentifiers(): void
    {
        $impersonation = new Impersonation(7, ['course' => 42, 'context' => 'c-9']);

        $this->assertSame(7, $impersonation->actorId);
        $this->assertSame(['course' => 42, 'context' => 'c-9'], $impersonation->limit);
        $this->assertSame([], (new Impersonation('0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44'))->limit);
    }

    /**
     * @param array<mixed> $limit
     */
    #[Test]
    #[DataProvider('refused')]
    public function refusesWhatIsNotAnIdentifier(int|string $actorId, array $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Impersonation($actorId, $limit);
    }

    /**
     * @return iterable<string, array{int|string, array<mixed>}>
     */
    public static function refused(): iterable
    {
        yield 'an empty actor id' => ['', []];

        yield 'a part with no name' => [7, [42]];

        yield 'an empty identifier' => [7, ['course' => '']];

        yield 'a list in place of an identifier' => [7, ['course' => [1, 2]]];

        yield 'an object in place of an identifier' => [7, ['person' => new stdClass()]];

        yield 'a number with decimals' => [7, ['course' => 1.5]];
    }

    #[Test]
    public function theFirstDispatchStampCarriesItsInstant(): void
    {
        $this->assertSame(1_800_000_000, (new FirstDispatchStamp(1_800_000_000))->at());

        $this->expectException(InvalidArgumentException::class);

        new FirstDispatchStamp(-1);
    }
}

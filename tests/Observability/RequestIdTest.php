<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Observability;

use InvalidArgumentException;
use Middag\Framework\Observability\RequestId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RequestId::class)]
final class RequestIdTest extends TestCase
{
    #[Test]
    public function thereIsNoneUntilSomebodySaysIt(): void
    {
        $id = new RequestId();
        self::assertNull($id->current());

        $id->set('r-1', 'x-9');
        self::assertSame(['r-1', 'x-9'], [$id->current(), $id->external()]);

        $id->set(null);
        self::assertSame([null, null], [$id->current(), $id->external()]);
    }

    #[Test]
    public function eachOneOfOursIsNewAndValid(): void
    {
        self::assertMatchesRegularExpression('/^(?!0{32})[0-9a-f]{32}$/D', RequestId::generate());
        self::assertTrue(RequestId::isValid(RequestId::generate()));
        self::assertNotSame(RequestId::generate(), RequestId::generate());
    }

    /** Another system may send one, and a message of the queue may keep one of ours. */
    #[Test]
    public function anIdOfAnotherLengthIsStillValid(): void
    {
        foreach (['a', '0123456789abcdef', '0f8fad5b-d9cb-469f-a165-70867728950e', str_repeat('a', 64)] as $id) {
            self::assertTrue(RequestId::isValid($id), $id);
        }
    }

    #[Test]
    #[DataProvider('refused')]
    public function whatIsNotAnIdIsRefused(mixed $value): void
    {
        self::assertFalse(RequestId::isValid($value));

        if (is_string($value)) {
            $this->expectException(InvalidArgumentException::class);
            (new RequestId())->set('r-1', $value);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];

        yield 'too long' => [str_repeat('a', 65)];

        yield 'a second line' => ["x\n{\"level\":\"error\"}"];

        yield 'a line end' => ["x\n"];

        yield 'a space' => ['x 9'];

        yield 'a letter out of the list' => ['é'];

        yield 'no text' => [9];

        yield 'nothing' => [null];
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy;

use Closure;
use InvalidArgumentException;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\ErasureResult;
use Middag\Framework\Privacy\ExportResult;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\Framework\Privacy\PlaceFailedException;
use Middag\Framework\Tests\Privacy\Fixture\KeepReason;
use Middag\Framework\Tests\Privacy\Fixture\MemoryPlace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * One step exports or erases a person in every place, and the answer names
 * every place.
 *
 * @internal
 */
#[CoversClass(PersonalData::class)]
#[CoversClass(ExportResult::class)]
#[CoversClass(ErasureResult::class)]
#[CoversClass(PlaceFailedException::class)]
final class PersonalDataTest extends TestCase
{
    /** @var list<string> each line of the log, with its context */
    private array $log = [];

    #[Test]
    public function aPlaceThatIsNotResumableAlsoGoesInParts(): void
    {
        $notes = array_map(static fn (int $i): string => 'note ' . $i, range(1, 205));
        $data = new PersonalData(new ServiceLocator(['memory' => static fn (): MemoryPlace => new MemoryPlace(['ana' => $notes])]));

        for ($sizes = [], $next = null; $sizes === [] || $next !== null;) {
            $part = $data->exportPart('memory', 'ana', $next);
            $sizes[] = \count($part->items);
            $next = $part->next;
        }

        $this->assertSame([100, 100, 5], $sizes);
        $this->assertNull($data->erasePart('memory', 'ana')->next);
    }

    #[Test]
    public function theExportGivesEveryItemOfEveryPlace(): void
    {
        $written = [];
        $data = $this->data([
            'notes' => new MemoryPlace(['ana' => ['one', 'two'], 'bia' => ['three']]),
            'photos' => new MemoryPlace(['bia' => ['four']]),
        ]);

        $result = $data->export('ana', static function (string $place, array $item) use (&$written): void {
            $written[] = [$place, $item];
        });

        $this->assertSame([['notes', ['text' => 'one']], ['notes', ['text' => 'two']]], $written);
        $this->assertSame(['notes' => 2, 'photos' => 0], $result->exported);
        $this->assertSame([], $result->failed);
        $this->assertTrue($result->isComplete());
    }

    #[Test]
    public function aPlaceThatFailsIsNamedAndTheOthersAreExported(): void
    {
        $written = [];
        $data = $this->data([
            'notes' => new MemoryPlace(['ana' => ['one', 'two']], new RuntimeException('Ana could not be read')),
            'broken' => static fn (): never => throw new RuntimeException('Ana has no folder'),
            'photos' => new MemoryPlace(['ana' => ['three']]),
        ]);

        $result = $data->export('ana', static function (string $place, array $item) use (&$written): void {
            $written[] = $item['text'];
        });

        $this->assertSame(['one', 'three'], $written, 'What a place gave before it failed was already delivered.');
        $this->assertSame(['photos' => 1], $result->exported);
        $this->assertSame(['notes', 'broken'], $result->failed);
        $this->assertFalse($result->isComplete());
    }

    #[Test]
    public function aFailureOfWhoReceivesTheExportIsNotOfAPlace(): void
    {
        $data = $this->data(['notes' => new MemoryPlace(['ana' => ['one']])]);

        $this->expectExceptionObject(new RuntimeException('The disk is full.'));

        $data->export('ana', static fn (): never => throw new RuntimeException('The disk is full.'));
    }

    #[Test]
    public function theErasureSaysWhatHappenedInEachPlace(): void
    {
        $data = $this->data([
            'notes' => new MemoryPlace(['ana' => ['one', 'two'], 'bia' => ['three']]),
            'photos' => new MemoryPlace(),
        ]);

        $result = $data->erase('ana');

        $this->assertTrue($result->isComplete());
        $this->assertSame(['notes', 'photos'], array_keys($result->places));
        $this->assertSame(2, $result->places['notes']->erased);
        $this->assertTrue($result->places['photos']->nothingToErase());
        $this->assertSame(
            '{"places":{"notes":{"erased":2,"anonymized":0,"kept":[],"detached":0,"expiring":[]},"photos":{"erased":0,"anonymized":0,"kept":[],"detached":0,"expiring":[]}},"failed":[]}',
            json_encode($result),
        );
        $this->assertSame(['notes' => 1, 'photos' => 0], $data->export('bia', static function (): void {})->exported);
    }

    #[Test]
    public function anErasureThatStoppedHalfwayIsCompletedByCallingItAgain(): void
    {
        $photos = new MemoryPlace(['ana' => ['photo']], new RuntimeException('The folder is locked.'));
        $data = $this->data(['photos' => $photos, 'notes' => new MemoryPlace(['ana' => ['one']])]);

        $first = $data->erase('ana');

        $this->assertFalse($first->isComplete());
        $this->assertSame(['photos'], $first->failed);
        $this->assertSame(1, $first->places['notes']->erased, 'The place after the one that failed did its part.');

        $photos->failure = null;
        $second = $data->erase('ana');

        $this->assertTrue($second->isComplete());
        $this->assertSame(1, $second->places['photos']->erased);
        $this->assertTrue($second->places['notes']->nothingToErase());
        $this->assertTrue($data->erase('ana')->isComplete());
    }

    #[Test]
    public function oneNameReachesOnlyThatPlace(): void
    {
        $notes = new MemoryPlace(['ana' => ['one', 'two', 'three']]);
        $photos = new MemoryPlace(['ana' => ['photo']]);
        $data = $this->data(['notes' => $notes, 'photos' => $photos]);

        $this->assertSame(['notes', 'photos'], $data->names());

        foreach ($data->exportFrom('notes', 'ana') as $position => $item) {
            $this->assertSame(0, $position);
            $this->assertSame(['text' => 'one'], $item);

            break;
        }

        $this->assertSame(1, $notes->read, 'The items are read as they are asked for.');
        $this->assertSame(3, $data->eraseFrom('notes', 'ana')->erased);
        $this->assertSame(['ana' => ['photo']], $photos->texts);
    }

    #[Test]
    public function theFailureOfOnePlaceNamesItAndItsClassOnly(): void
    {
        $data = $this->data(['notes' => new MemoryPlace(['ana' => ['one']], new RuntimeException('Ana could not be read'))]);
        $calls = [
            static fn (): PlaceErasure => $data->eraseFrom('notes', 'ana'),
            static fn (): array => iterator_to_array($data->exportFrom('notes', 'ana')),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('The failure of the place reaches the caller.');
            } catch (PlaceFailedException $e) {
                $this->assertSame('notes', $e->place);
                $this->assertSame(RuntimeException::class, $e->failure);
                $this->assertStringNotContainsString('Ana', (string) $e);
                $this->assertNull($e->getPrevious());
            }
        }
    }

    #[Test]
    public function theLogHasThePlaceAndTheResultAndNothingOfThePerson(): void
    {
        $data = $this->data([
            'notes' => new MemoryPlace(['ana' => ['a secret']]),
            'photos' => new MemoryPlace(['ana' => ['a photo']], new RuntimeException('ana could not be read')),
        ]);

        $data->export('ana', static function (): void {});
        $data->erase('ana');

        $this->assertSame([
            'info Personal data was exported from a place. {"place":"notes","items":1}',
            'error A place of personal data failed. {"operation":"export","place":"photos","exception_class":"RuntimeException"}',
            'info Personal data was erased in a place. {"place":"notes","erased":1,"anonymized":0,"kept":[],"detached":0,"expiring":[]}',
            'error A place of personal data failed. {"operation":"erase","place":"photos","exception_class":"RuntimeException"}',
        ], $this->log);
    }

    #[Test]
    public function aLogThatFailsDoesNotStopTheErasure(): void
    {
        $places = ['notes' => static fn (): MemoryPlace => new MemoryPlace(['ana' => ['one']]), 'photos' => static fn (): MemoryPlace => new MemoryPlace(['ana' => ['two']])];
        $data = new PersonalData(new ServiceLocator($places), new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('No space left.');
            }
        });

        $this->assertSame(['notes', 'photos'], array_keys($data->erase('ana')->places));
    }

    #[Test]
    #[DataProvider('nobody')]
    public function anEmptyPersonIsRefusedBeforeAnyPlaceIsCalled(int|string $nobody): void
    {
        $place = new MemoryPlace(['' => ['of nobody'], 0 => ['of nobody']]);
        $data = $this->data(['notes' => $place]);
        $refused = 0;

        foreach ([
            static fn (): ErasureResult => $data->erase($nobody),
            static fn (): PlaceErasure => $data->eraseFrom('notes', $nobody),
            static fn (): ExportResult => $data->export($nobody, static function (): void {}),
            static fn (): iterable => $data->exportFrom('notes', $nobody),
        ] as $call) {
            try {
                $call();
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }

        $this->assertSame(4, $refused);
        $this->assertSame(0, $place->read);
        $this->assertCount(2, $place->texts);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function nobody(): iterable
    {
        yield 'empty' => [''];

        yield 'spaces' => ['  '];

        yield 'zero' => [0];

        yield 'zero as text' => ['0'];
    }

    #[Test]
    public function anUnknownNameIsRefusedAtOnce(): void
    {
        $data = $this->data(['notes' => new MemoryPlace()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"photos"');

        $data->exportFrom('photos', 'ana');
    }

    #[Test]
    public function withNoPlaceTheAnswerIsEmpty(): void
    {
        $data = $this->data([]);

        $this->assertSame([], $data->names());
        $this->assertSame([], $data->erase('ana')->places);
        $this->assertTrue($data->erase('ana')->isComplete());
    }

    #[Test]
    public function whatIsKeptGoesToTheLogByItsCode(): void
    {
        $place = $this->createStub(PersonalDataPlaceInterface::class);
        $place->method('erase')->willReturn(PlaceErasure::of(detached: 3)->withKept(KeepReason::Contract, 2)->withExpiring(7));

        $this->assertTrue($this->data(['notes' => $place])->erase('ana')->isComplete(), 'To keep with a reason is to do its part.');
        $this->assertSame(['info Personal data was erased in a place. {"place":"notes","erased":0,"anonymized":0,"kept":{"contract":2},"detached":3,"expiring":{"7":1}}'], $this->log);
    }

    /**
     * @param array<string, Closure|PersonalDataPlaceInterface> $places
     */
    private function data(array $places): PersonalData
    {
        $lines = &$this->log;
        $logger = new class($lines) extends AbstractLogger {
            /**
             * @param list<string> $lines
             */
            public function __construct(private array &$lines) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = (is_string($level) ? $level : '') . ' ' . $message . ' ' . json_encode($context);
            }
        };

        return new PersonalData(new ServiceLocator(array_map(
            static fn (Closure|PersonalDataPlaceInterface $place): Closure => $place instanceof Closure ? $place : static fn (): PersonalDataPlaceInterface => $place,
            $places,
        )), $logger);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

use Generator;
use InvalidArgumentException;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\Contract\ResumablePlaceInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Throwable;

/**
 * Exports or erases the data of one person in every place that the modules
 * declare ({@see PersonalDataPlaceInterface}), in one step.
 *
 * **It does not check who is asking.** The caller checks the permission first,
 * and that the request is really of that person. An erasure cannot be undone.
 *
 * A place that fails does not stop the others, and is in the answer by name.
 * The log has the name of each place, the numbers of its result and the class
 * of a failure, and never the person, a value or the text of an exception.
 *
 * Only the places of the container are reached. A module that is switched off
 * has no service in it, so its places are neither called nor named, although
 * its data is still there.
 *
 * In a host with its own privacy tool, that tool is the way in, and the adapter
 * calls {@see self::exportFrom()} and {@see self::eraseFrom()} for each name.
 *
 * @api
 */
final readonly class PersonalData
{
    /** The tag of a place. A service that implements the contract has it by autoconfiguration. */
    public const string PLACE_TAG = 'middag.personal_data_place';

    /** The items of one part of a place that is read again from the start. */
    private const int PART = 100;

    private LoggerInterface $logger;

    /**
     * @param ServiceProviderInterface<PersonalDataPlaceInterface> $places the places by name, each one built when it is called
     */
    public function __construct(
        private ServiceProviderInterface $places,
        ?LoggerInterface $logger = null,
    ) {
        // A log that fails never stops an erasure halfway.
        $this->logger = new FailSafeLogger($logger ?? new NullLogger());
    }

    /**
     * The names of the places. No place is built.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->places->getProvidedServices());
    }

    /**
     * Give every item of every place to `$write`, one at a time.
     *
     * An exception of `$write` is not of a place: it stops the export and goes
     * to the caller.
     *
     * @param callable(string $place, array<string, mixed> $item): void $write
     *
     * @throws InvalidArgumentException when the person is empty
     */
    public function export(int|string $person, callable $write): ExportResult
    {
        $this->assertPerson($person);
        $exported = [];
        $failed = [];

        foreach ($this->names() as $place) {
            $count = 0;

            try {
                foreach ($this->items($place, $person) as $item) {
                    $write($place, $item);
                    ++$count;
                }

                $exported[$place] = $count;
            } catch (PlaceFailedException) {
                $failed[] = $place;
            }
        }

        return new ExportResult($exported, $failed);
    }

    /**
     * Erase the person in every place. It cannot be undone. Calling it again is
     * safe, and completes an erasure in which a place failed.
     *
     * Call it outside a transaction: one place that fails would undo the others,
     * and the answer would still say that they are done.
     *
     * @throws InvalidArgumentException when the person is empty
     */
    public function erase(int|string $person): ErasureResult
    {
        $this->assertPerson($person);
        $places = [];
        $failed = [];

        foreach ($this->names() as $place) {
            try {
                $places[$place] = $this->eraseFrom($place, $person);
            } catch (PlaceFailedException) {
                $failed[] = $place;
            }
        }

        return new ErasureResult($places, $failed);
    }

    /**
     * The items of one place, read as they are asked for. Who needs only one
     * page stops when it has it.
     *
     * @return iterable<int, array<string, mixed>>
     *
     * @throws InvalidArgumentException when no place has this name, or the person is empty
     * @throws PlaceFailedException     when the place fails, while the items are read
     */
    public function exportFrom(string $place, int|string $person): iterable
    {
        $this->assertPlace($place);
        $this->assertPerson($person);

        return $this->items($place, $person);
    }

    /**
     * Erase the person in one place. It cannot be undone, and calling it again
     * is safe.
     *
     * @throws InvalidArgumentException when no place has this name, or the person is empty
     * @throws PlaceFailedException     when the place fails
     */
    public function eraseFrom(string $place, int|string $person): PlaceErasure
    {
        $this->assertPlace($place);
        $this->assertPerson($person);

        try {
            $erasure = $this->places->get($place)->erase($person);
        } catch (Throwable $e) {
            throw $this->failure('erase', $place, $e);
        }

        $this->tellErasure($place, $erasure);

        return $erasure;
    }

    /**
     * One part of the export of a place, for a host that works inside a limit of
     * time. A {@see ResumablePlaceInterface} says where it stopped; any other
     * place is read again from the start, up to where the part before ended.
     *
     * @param null|string $after the `next` of the part before, or null for the first one
     *
     * @throws InvalidArgumentException when no place has this name, or the person is empty
     * @throws PlaceFailedException     when the place fails
     */
    public function exportPart(string $place, int|string $person, ?string $after = null): ExportPart
    {
        $this->assertPlace($place);
        $this->assertPerson($person);

        try {
            $service = $this->places->get($place);

            if ($service instanceof ResumablePlaceInterface) {
                $part = $service->exportPart($person, $after);
                $this->logger->info('Personal data was exported from a place, in part.', ['place' => $place, 'items' => \count($part->items), 'last' => $part->next === null]);

                return $part;
            }
        } catch (Throwable $e) {
            throw $this->failure('export', $place, $e);
        }

        $before = (int) $after;
        $items = [];

        foreach ($this->items($place, $person) as $index => $item) {
            if ($index < $before) {
                $this->closeFiles($item);

                continue;
            }

            if (\count($items) === self::PART) {
                $this->closeFiles($item);

                return new ExportPart($items, (string) $index);
            }

            $items[] = $item;
        }

        return new ExportPart($items);
    }

    /**
     * One part of the erasure of a place, for a host that works inside a limit of
     * time. A place that is not a {@see ResumablePlaceInterface} does all of it.
     *
     * @param null|string $after the `next` of the part before, or null for the first one
     *
     * @throws InvalidArgumentException when no place has this name, or the person is empty
     * @throws PlaceFailedException     when the place fails
     */
    public function erasePart(string $place, int|string $person, ?string $after = null): ErasurePart
    {
        $this->assertPlace($place);
        $this->assertPerson($person);

        try {
            $service = $this->places->get($place);
            $part = $service instanceof ResumablePlaceInterface ? $service->erasePart($person, $after) : new ErasurePart($service->erase($person));
        } catch (Throwable $e) {
            throw $this->failure('erase', $place, $e);
        }

        $this->tellErasure($place, $part->erasure);

        return $part;
    }

    /**
     * Who skips an item has to close the files that are open in it.
     *
     * @param array<array-key, mixed> $item
     */
    private function closeFiles(array $item): void
    {
        array_walk_recursive($item, static function (mixed $value): void {
            if ($value instanceof OpenFileInterface) {
                $value->close();
            }
        });
    }

    private function tellErasure(string $place, PlaceErasure $erasure): void
    {
        $this->logger->info('Personal data was erased in a place.', [
            'place' => $place,
            'erased' => $erasure->erased,
            'anonymized' => $erasure->anonymized,
            'kept' => $erasure->kept,
            'detached' => $erasure->detached,
            'expiring' => $erasure->expiring,
        ]);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function items(string $place, int|string $person): Generator
    {
        $count = 0;

        try {
            foreach ($this->places->get($place)->export($person) as $item) {
                yield $item;
                ++$count;
            }
        } catch (Throwable $e) {
            throw $this->failure('export', $place, $e);
        }

        $this->logger->info('Personal data was exported from a place.', ['place' => $place, 'items' => $count]);
    }

    private function failure(string $operation, string $place, Throwable $e): PlaceFailedException
    {
        $this->logger->error('A place of personal data failed.', [
            'operation' => $operation,
            'place' => $place,
            'exception_class' => $e::class,
        ]);

        return new PlaceFailedException($place, $e::class);
    }

    private function assertPlace(string $place): void
    {
        if (!$this->places->has($place)) {
            throw new InvalidArgumentException(\sprintf('No place of personal data has the name "%s".', $place));
        }
    }

    /**
     * An empty id, or the 0 that a host gives to nobody, would reach the rows
     * that have no person.
     */
    private function assertPerson(int|string $person): void
    {
        if (\in_array(trim((string) $person), ['', '0'], true)) {
            throw new InvalidArgumentException('The person has no identifier.');
        }
    }
}

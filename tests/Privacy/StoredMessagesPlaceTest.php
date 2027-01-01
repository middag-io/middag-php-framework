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

use DateTimeImmutable;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\DoctrineStoredMessages;
use Middag\Framework\Privacy\Contract\StoredMessagesInterface;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\Framework\Privacy\StoredMessageState;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Privacy\Fixture\GradeMessage;
use Middag\Framework\Tests\Privacy\Fixture\OwnMessagesPlace;
use Middag\Framework\Tests\Privacy\Support\MessageStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * What the person receives of the messages that a store has, and what an erasure
 * does with each one.
 *
 * @internal
 */
#[CoversClass(StoredMessagesPlace::class)]
#[CoversClass(DoctrineStoredMessages::class)]
final class StoredMessagesPlaceTest extends TestCase
{
    private MessageStore $store;

    protected function setUp(): void
    {
        $this->store = new MessageStore();
    }

    #[Test]
    public function theMessageOfThePersonLeavesWithItsFieldsAndIsErased(): void
    {
        $course = $this->store->put(7, sender: 3);

        [$item] = $this->export(7);

        $this->assertSame(['id', 'message', 'state', 'since', 'fields'], array_keys($item));
        $this->assertSame(GradeMessage::class, $item['message']);
        $this->assertSame('failed', $item['state']);
        $this->assertEqualsWithDelta(time(), strtotime((string) $item['since']), 5);
        $this->assertSame(['student' => 7, 'course' => $course], $item['fields']);
        $this->assertSame(1, $this->store->place()->erase(7)->erased);
        $this->assertSame(0, $this->store->count());
    }

    #[Test]
    public function whoOnlySentItSeesNothingOfWhatItCarriesAndItStays(): void
    {
        $this->store->put(8, sender: 3, more: ['name' => 'Ana']);

        [$item] = $this->export(3);

        $this->assertSame(['id', 'message', 'state', 'since', 'kept_after_erasure'], array_keys($item));
        $this->assertSame('only_sent', $item['kept_after_erasure']);
        $erasure = $this->store->place()->erase(3);
        $this->assertSame([0, ['only_sent' => 1]], [$erasure->erased, $erasure->kept]);
        $this->assertSame(1, $this->store->count());
    }

    #[Test]
    public function whoActedAsAnotherPersonSentItToo(): void
    {
        $this->store->put(8, sender: 4, actor: 'support-1');

        $this->assertCount(1, $this->export(4));
        $this->assertCount(1, $this->export('support-1'));
        $this->assertSame([], $this->export(5));
    }

    #[Test]
    public function aMessageThatSaysOfNobodyIsOfWhoSentItOnlyAsSent(): void
    {
        $this->store->put(null, sender: 3);

        $this->assertArrayNotHasKey('fields', $this->export(3)[0]);
        $this->assertSame([], $this->export(8));
    }

    #[Test]
    public function noSecretLeavesAndTheFieldIsStillThere(): void
    {
        $this->store->put('7', more: [
            'api_token' => 'k-111',
            'colleague' => 'Bia',
            'login' => ['password' => 'k-222', 'place' => 'home'],
            'link' => 'https://site.test/reset?code=k-333',
            'email' => 'ana@example.test',
        ]);

        $fields = $this->export(7)[0]['fields'];

        $this->assertSame('[REDACTED]', $fields['api_token']);
        $this->assertSame('[REDACTED]', $fields['colleague']);
        $this->assertSame(['password' => '[REDACTED]', 'place' => 'home'], $fields['login']);
        $this->assertSame('https://site.test/reset?[REDACTED]', $fields['link']);
        $this->assertSame('[REDACTED]', $fields['email']);
        $this->assertArrayNotHasKey('absent', $fields);
    }

    #[Test]
    public function theTextOfTheFailureIsNotInTheCopy(): void
    {
        $this->store->put(7, sender: 7);

        $this->assertStringNotContainsString('Bia', json_encode($this->export(7), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aMessageThatWillStillRunIsKept(): void
    {
        $this->store->put(7, transport: 'async');

        $this->assertSame(['queued', 'queued'], [$this->export(7)[0]['state'], $this->export(7)[0]['kept_after_erasure']]);
        $this->assertSame(['queued' => 1], $this->store->place()->erase(7)->kept);
        $this->assertSame(1, $this->store->count());
    }

    #[Test]
    public function aMessageThatAWorkerIsRepeatingIsKeptUntilTheWorkerLeavesIt(): void
    {
        $this->store->put(7);
        $delivered = [...$this->store->transport('failed')->get()];
        $this->assertCount(1, $delivered);

        $this->assertSame(['retrying' => 1], $this->store->place()->erase(7)->kept);
        $this->assertSame('retrying', $this->export(7)[0]['kept_after_erasure']);

        $this->store->connection->executeStatement('UPDATE ' . MessageStore::TABLE . " SET delivered_at = '2020-01-01 00:00:00'");
        $this->assertSame(1, $this->store->place()->erase(7)->erased);
    }

    #[Test]
    public function theCopyOfAMessageThatRanIsErased(): void
    {
        $removed = 0;
        $store = new class($removed) implements StoredMessagesInterface {
            public function __construct(private int &$removed) {}

            public function messages(?string $after = null): iterable
            {
                yield new StoredMessage('1', new Envelope(new GradeMessage(7, 'one')), new DateTimeImmutable(), StoredMessageState::Done, fn (): bool => (bool) ++$this->removed);
            }
        };
        $place = new StoredMessagesPlace($store);

        [$item] = iterator_to_array($place->export(7), false);

        $this->assertSame('done', $item['state']);
        $this->assertArrayNotHasKey('kept_after_erasure', $item);
        $this->assertSame([1, []], [$place->erase(7)->erased, $place->erase(8)->kept]);
        $this->assertSame(1, $removed);
    }

    #[Test]
    public function aWorkerThatTakesTheMessageBetweenTheReadingAndTheRemovalKeepsIt(): void
    {
        $this->store->put(7);
        [$stored] = [...$this->store->transport('failed')->stored('failed', true)];
        $this->assertCount(1, [...$this->store->transport('failed')->get()]);

        $this->assertFalse($stored->remove());
        $this->assertSame(1, $this->store->count());
    }

    #[Test]
    public function aMessageThatCannotBeOpenedStopsNothingAndIsCountedInTheLog(): void
    {
        $this->store->put(7);
        $this->store->connection->executeStatement('UPDATE ' . MessageStore::TABLE . " SET body = 'not json, of Ana'");
        $this->store->put('broken', sender: 7);
        $course = $this->store->put(7);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . json_encode($context);
            }
        };

        $items = iterator_to_array($this->store->place($logger)->export(7), false);

        $this->assertSame([$course], array_column(array_column($items, 'fields'), 'course'));
        $this->assertSame(['warning{"count":2}'], $logger->lines);
        $this->assertSame(1, $this->store->place()->erase(7)->erased);
        $this->assertSame(2, $this->store->count());
    }

    #[Test]
    public function aMessageWhoseFieldsCannotBeReadIsSaidAndTheOthersLeave(): void
    {
        // A number that JSON has and PHP reads as infinite.
        $this->store->put(7);
        $this->store->connection->executeStatement('UPDATE ' . MessageStore::TABLE . ' SET body = ?', ['{"student":7,"course":"one","size":1e999}']);
        $course = $this->store->put(7);

        $items = $this->export(7);

        $this->assertCount(2, $items);
        $this->assertTrue($items[0]['fields_not_read']);
        $this->assertArrayNotHasKey('fields', $items[0]);
        $this->assertSame($course, $items[1]['fields']['course']);
        $this->assertSame(2, $this->store->place()->erase(7)->erased);
    }

    #[Test]
    public function everyPageIsReadAndAMessageThatWaitsForItsTimeToo(): void
    {
        for ($i = 0; $i < 205; ++$i) {
            $this->store->put($i % 5 === 0 ? 8 : 7, null, 'failed', [], null, new DelayStamp(3_600_000));
        }

        $this->assertCount(164, $this->export(7));
        $this->assertSame(164, $this->store->place()->erase(7)->erased);
        $this->assertTrue($this->store->place()->erase(7)->nothingToErase());
        $this->assertCount(41, $this->export(8));
    }

    #[Test]
    public function beforeTheFirstMessageThereIsNoTableAndNothingToSay(): void
    {
        $this->assertSame([], $this->export(7));
        $this->assertTrue($this->store->place()->erase(7)->nothingToErase());
    }

    #[Test]
    public function twoTransportsOfOneQueueAreReadOnce(): void
    {
        $this->store = new MessageStore(queues: ['async' => 'one', 'failed' => 'one']);
        $this->store->put(7);

        $this->assertCount(1, $this->export(7));
        $this->assertSame(1, $this->store->place()->erase(7)->erased);
    }

    #[Test]
    public function aMessageThatFailsDuringTheErasureIsNotLost(): void
    {
        $this->store->put(8);
        $this->store->put(7, transport: 'async');
        $seen = [];

        foreach ($this->store->messages()->messages() as $message) {
            $seen[] = $message->state->value;

            if (\count($seen) === 1) {
                [$envelope] = [...$this->store->transport('async')->get()];
                $this->store->transport('failed')->send($envelope);
                $this->store->transport('async')->ack($envelope);
            }
        }

        $this->assertSame(['queued', 'failed', 'failed'], $seen, 'seen twice, and never lost');
        $this->assertSame(1, $this->store->place()->erase(7)->erased);
    }

    #[Test]
    public function aMessageThatSomebodyRemovedMeanwhileIsNeitherErasedNorKept(): void
    {
        $this->store->put(7);
        [$stored] = [...$this->store->messages()->messages()];
        $this->store->connection->executeStatement('DELETE FROM ' . MessageStore::TABLE);

        $this->assertNull($stored->remove());
    }

    /**
     * @param array<string, int> $kept
     */
    #[Test]
    #[DataProvider('removals')]
    public function theErasureCountsWhatTheRemovalAnswered(?bool $answer, int $erased, array $kept): void
    {
        $store = new readonly class($answer) implements StoredMessagesInterface {
            public function __construct(private ?bool $answer) {}

            public function messages(?string $after = null): iterable
            {
                yield new StoredMessage('1', new Envelope(new GradeMessage(7, 'course')), new DateTimeImmutable('@1'), StoredMessageState::Failed, fn (): ?bool => $this->answer);
            }
        };
        $place = new StoredMessagesPlace($store);

        foreach ([$place->erase(7), $place->erasePart(7)->erasure] as $erasure) {
            $this->assertSame([$erased, $kept], [$erasure->erased, $erasure->kept]);
        }
    }

    /**
     * @return iterable<string, array{null|bool, int, array<string, int>}>
     */
    public static function removals(): iterable
    {
        yield 'it is gone by this call' => [true, 1, []];

        yield 'a worker has it' => [false, 0, ['retrying' => 1]];

        yield 'it was no longer there' => [null, 0, []];
    }

    #[Test]
    public function aTransportMayHaveANumberAsItsName(): void
    {
        $this->store = new MessageStore(queues: ['1' => 'default', 'failed' => 'failed']);
        $this->store->put(7, transport: '1');
        $this->store->put(7);
        $ids = array_column($this->export(7), 'id');

        $this->assertSame(['1:1', 'failed:2'], $ids);
        $this->assertCount(1, [...$this->store->messages()->messages('1:1')]);
    }

    #[Test]
    public function thePartsGiveTheSameAsTheWhole(): void
    {
        $this->store->connection->beginTransaction();

        for ($i = 0; $i < 4100; ++$i) {
            $this->store->put($i % 41 === 0 ? 7 : 8, transport: $i % 2 === 0 ? 'async' : 'failed');
        }

        $this->store->connection->commit();
        $whole = $this->export(7);
        $data = $this->data();

        for ($items = [], $parts = 0, $next = null; $parts === 0 || $next !== null; ++$parts) {
            $part = $data->exportPart(StoredMessagesPlace::name(), 7, $next);
            $items = [...$items, ...$part->items];
            $next = $part->next;
        }

        $this->assertCount(100, $whole);
        $this->assertSame($whole, $items);
        $this->assertGreaterThan(2, $parts);

        for ($erased = 0, $kept = 0, $parts = 0, $next = null; $parts === 0 || $next !== null; ++$parts) {
            $part = $data->erasePart(StoredMessagesPlace::name(), 7, $next);
            $erased += $part->erasure->erased;
            $kept += $part->erasure->kept['queued'] ?? 0;
            $next = $part->next;
        }

        $this->assertSame([50, 50, 3], [$erased, $kept, $parts]);
        $this->assertCount(50, $this->export(7));
    }

    #[Test]
    public function theContainerDeclaresItOnlyWithADoctrineTransport(): void
    {
        $this->assertSame([], $this->declared('in-memory://')->names());
        $this->assertSame([StoredMessagesPlace::name()], $this->declared('doctrine://default')->names());
    }

    #[Test]
    public function aPlaceOfTheApplicationWithTheSameNameIsTheOnlyOne(): void
    {
        $data = $this->declared('doctrine://default', static function (ContainerBuilder $container): void {
            $container->register(OwnMessagesPlace::class, OwnMessagesPlace::class)->setAutoconfigured(true);
        });

        $this->assertSame([StoredMessagesPlace::name()], $data->names());
        $this->assertSame(41, $data->erase(7)->places[StoredMessagesPlace::name()]->erased);
    }

    private function data(): PersonalData
    {
        return new PersonalData(new ServiceLocator([StoredMessagesPlace::name() => fn (): StoredMessagesPlace => $this->store->place()]));
    }

    private function declared(string $dsn, ?callable $customize = null): PersonalData
    {
        $options = new MessengerOptions(['async' => new TransportOptions($dsn), 'failed' => new TransportOptions($dsn)], 'failed');
        $data = BusContainer::build([], $options, $customize === null ? null : $customize(...))->get(PersonalData::class);
        $this->assertInstanceOf(PersonalData::class, $data);

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function export(int|string $person): array
    {
        return iterator_to_array($this->store->place()->export($person), false);
    }
}

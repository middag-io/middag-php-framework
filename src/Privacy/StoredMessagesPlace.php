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
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Middag\Framework\Privacy\Contract\PersonalMessageInterface;
use Middag\Framework\Privacy\Contract\ResumablePlaceInterface;
use Middag\Framework\Privacy\Contract\StoredMessagesInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Throwable;

/**
 * The place of the messages that a store has: the ones that failed, the ones still
 * in the queue, and the ones that ran and whose copy a host keeps (FW-027).
 *
 * - A message of the person ({@see PersonalMessageInterface}) leaves in the copy
 *   with its fields. The value of a field with the name of a secret, of one that
 *   the message leaves out, and what looks like a secret inside a text are hidden,
 *   and the field is still there. An erasure removes it when it failed or already ran. One that
 *   will still run, or is being repeated now, is kept.
 * - A message that the person only sent is in the copy with its name and its time
 *   and nothing of what it carries, and an erasure keeps it: it may be about
 *   somebody else.
 * - An item that an erasure would keep says why in `kept_after_erasure`, with a case
 *   of {@see StoredMessageKept}.
 * - When the fields of a message cannot be read, only its item goes without them,
 *   with `fields_not_read`.
 * - The text of the failure is never in the copy, because it may name another
 *   person.
 * - A message that cannot be opened, or that does not say whose it is and was not
 *   sent by the person, is in no answer. The log says how many could not be opened.
 *
 * An application that has a place of its own over the same messages gives it the
 * name of this one, and then this one is not used.
 *
 * @api
 */
final readonly class StoredMessagesPlace implements ResumablePlaceInterface
{
    /** The messages that one part reads: a second or less, and far from the limit of a web request. */
    private const int READ = 2000;

    /** The items of one part of the export. */
    private const int ITEMS = 100;

    private LoggerInterface $logger;

    private SecretRedactorInterface $redactor;

    private SecretTextRedactor $text;

    public function __construct(
        private StoredMessagesInterface $store,
        ?SecretRedactorInterface $redactor = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->redactor = $redactor ?? new DefaultSecretRedactor();
        $this->text = new SecretTextRedactor($this->redactor);
        $this->logger = new FailSafeLogger($logger ?? new NullLogger());
    }

    /**
     * Declares the place over a store of the container, before it compiles.
     */
    public static function register(ContainerBuilder $container, Reference $store): void
    {
        $container->register(self::class, self::class)
            ->setArguments([
                $store,
                new Reference(SecretRedactorInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag(PersonalData::PLACE_TAG);
    }

    public static function name(): string
    {
        return 'middag.messages';
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->read($person) as [$stored, $class, $mine]) {
            if ($class !== null) {
                yield $this->item($stored, $class, $mine);
            }
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        return $this->eraseSome($person, null, PHP_INT_MAX)->erasure;
    }

    public function exportPart(int|string $person, ?string $after = null): ExportPart
    {
        $items = [];
        $read = 0;

        foreach ($this->read($person, $after) as [$stored, $class, $mine]) {
            if ($class !== null) {
                $items[] = $this->item($stored, $class, $mine);
            }

            if (++$read === self::READ || \count($items) === self::ITEMS) {
                return new ExportPart($items, $stored->id);
            }
        }

        return new ExportPart($items);
    }

    public function erasePart(int|string $person, ?string $after = null): ErasurePart
    {
        return $this->eraseSome($person, $after, self::READ);
    }

    private function eraseSome(int|string $person, ?string $after, int $limit): ErasurePart
    {
        $erased = 0;
        $kept = [];
        $read = 0;
        $next = null;

        foreach ($this->read($person, $after) as [$stored, $class, $mine]) {
            if ($class !== null) {
                $reason = $this->reasonToKeep($stored, $mine);
                $removed = $reason instanceof StoredMessageKept ? null : $stored->remove();

                if ($removed === true) {
                    ++$erased;
                } elseif ($reason instanceof StoredMessageKept || $removed === false) {
                    // One that a worker took after it was read is being repeated.
                    $kept[] = $reason ?? StoredMessageKept::Retrying;
                }
            }

            if (++$read === $limit) {
                $next = $stored->id;

                break;
            }
        }

        $erasure = PlaceErasure::of(erased: $erased);

        foreach ($kept as $reason) {
            $erasure = $erasure->withKept($reason);
        }

        return new ErasurePart($erasure, $next);
    }

    /**
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    private function item(StoredMessage $stored, string $class, ?PersonalMessageInterface $mine): array
    {
        $item = [
            'id' => $stored->id,
            'message' => $class,
            'state' => $stored->state->value,
            'since' => $stored->since->format(DATE_ATOM),
        ];

        if ($mine instanceof PersonalMessageInterface) {
            try {
                $item['fields'] = $this->fields($mine);
            } catch (Throwable) {
                // One value that cannot be written never takes the copy of the others.
                $item['fields_not_read'] = true;
            }
        }

        $reason = $this->reasonToKeep($stored, $mine);

        return $reason instanceof StoredMessageKept ? $item + ['kept_after_erasure' => $reason->value] : $item;
    }

    private function reasonToKeep(StoredMessage $stored, ?PersonalMessageInterface $mine): ?StoredMessageKept
    {
        return match (true) {
            !$mine instanceof PersonalMessageInterface => StoredMessageKept::OnlySent,
            $stored->state === StoredMessageState::Queued => StoredMessageKept::Queued,
            $stored->state === StoredMessageState::Retrying => StoredMessageKept::Retrying,
            $stored->state === StoredMessageState::Failed, $stored->state === StoredMessageState::Done => null,
        };
    }

    /**
     * Every message, so that who reads can stop anywhere. The second part is null
     * when the message has nothing of the person. The third one is the message when
     * it is of the person, and null when the person only sent it.
     *
     * @return Generator<int, array{StoredMessage, null|class-string, null|PersonalMessageInterface}>
     */
    private function read(int|string $person, ?string $after = null): Generator
    {
        $unreadable = 0;

        try {
            foreach ($this->store->messages($after) as $stored) {
                $message = $stored->envelope?->getMessage();

                try {
                    $owner = $message instanceof PersonalMessageInterface ? $message->personId() : null;
                } catch (Throwable) {
                    $message = null;
                    $owner = null;
                }

                if ($message === null) {
                    ++$unreadable;
                }

                yield match (true) {
                    $message instanceof PersonalMessageInterface && $this->same($owner, $person) => [$stored, $message::class, $message],
                    $message !== null && $this->sentBy($stored->envelope?->last(UserContextStamp::class), $person) => [$stored, $message::class, null],
                    default => [$stored, null, null],
                };
            }
        } finally {
            // Also when who reads stops before the end.
            if ($unreadable > 0) {
                $this->logger->warning('Some stored messages could not be opened, so it is not known whose data they have.', ['count' => $unreadable]);
            }
        }
    }

    /**
     * Who acts as another person sent it too.
     */
    private function sentBy(?UserContextStamp $context, int|string $person): bool
    {
        return $this->same($context?->getUserId(), $person) || $this->same($context?->getImpersonation()?->actorId, $person);
    }

    /**
     * An id is a number in one host and a text in the store of another.
     */
    private function same(int|string|null $id, int|string $person): bool
    {
        return $id !== null && (string) $id === (string) $person;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function fields(PersonalMessageInterface $message): array
    {
        // As the queue keeps them: plain values, whatever toPayload() gives.
        $fields = (array) json_decode(json_encode($message->toPayload(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);

        foreach ($message->fieldsLeftOut() as $name) {
            if (\array_key_exists($name, $fields)) {
                $fields[$name] = DefaultSecretRedactor::REDACTED;
            }
        }

        $fields = $this->redactor->redact($fields);
        array_walk_recursive($fields, function (mixed &$value): void {
            $value = \is_string($value) ? $this->text->redact($value) : $value;
        });

        return $fields;
    }
}

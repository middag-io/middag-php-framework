<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\Contract\PersonalMessageInterface;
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
final readonly class StoredMessagesPlace implements PersonalDataPlaceInterface
{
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
        foreach ($this->of($person) as [$stored, $class, $mine]) {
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

            yield $reason instanceof StoredMessageKept ? $item + ['kept_after_erasure' => $reason->value] : $item;
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        $erased = 0;
        $kept = PlaceErasure::nothing();

        foreach ($this->of($person) as [$stored, , $mine]) {
            // One that a worker took after it was read is being repeated.
            $reason = $this->reasonToKeep($stored, $mine) ?? ($stored->remove() ? null : StoredMessageKept::Retrying);

            if ($reason instanceof StoredMessageKept) {
                $kept = $kept->withKept($reason);
            } else {
                ++$erased;
            }
        }

        $erasure = PlaceErasure::of(erased: $erased);

        foreach (StoredMessageKept::cases() as $reason) {
            $erasure = $erasure->withKept($reason, $kept->kept[$reason->value] ?? 0);
        }

        return $erasure;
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
     * What the person owns or sent. The third part is the message when it is of
     * the person, and null when the person only sent it.
     *
     * @return iterable<array{StoredMessage, class-string, null|PersonalMessageInterface}>
     */
    private function of(int|string $person): iterable
    {
        $unreadable = 0;

        foreach ($this->store->messages() as $stored) {
            $message = $stored->envelope?->getMessage();

            try {
                $owner = $message instanceof PersonalMessageInterface ? $message->personId() : null;
            } catch (Throwable) {
                $message = null;
                $owner = null;
            }

            if ($message === null) {
                ++$unreadable;

                continue;
            }

            if ($message instanceof PersonalMessageInterface && $this->same($owner, $person)) {
                yield [$stored, $message::class, $message];
            } elseif ($this->sentBy($stored->envelope?->last(UserContextStamp::class), $person)) {
                yield [$stored, $message::class, null];
            }
        }

        if ($unreadable > 0) {
            $this->logger->warning('Some stored messages could not be opened, so it is not known whose data they have.', ['count' => $unreadable]);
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

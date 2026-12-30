<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Command;

use DateTimeImmutable;
use JsonException;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\RequestIdStamp;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Bus\Schedule\TurnStamp;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Observability\RequestId;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * Transport serializer that round-trips commands through their own
 * toPayload()/fromPayload(). Lets persistent transports (Doctrine, a host
 * queue) store a command as plain primitives: no reflection, no PHP
 * serialize(), no class named by the row other than a {@see CommandInterface}.
 *
 * This is a deliberate exception to Symfony's own
 * {@see Serializer}, which instantiates the class named by the `type` header
 * and every `X-Message-Stamp-*` class.
 *
 * - `encode()` accepts a message only if it implements {@see CommandInterface},
 *   plus the one envelope Symfony 8.1 builds around a decode failure
 *   (re-emitted, never decoded: see {@see self::encodeDecodingFailure()}).
 * - `decode()` accepts a `type` header only if it is a well-formed class name
 *   of a subclass of {@see CommandInterface}. The name is checked for shape
 *   before the autoloader sees it, so a header cannot steer the autoloader
 *   at a path.
 * - A closed list of stamps is written and read, each under a stable alias in
 *   `X-Message-Stamp-<alias>` (see {@see self::STAMP_ALIASES}). The prefix
 *   mirrors Symfony's convention, the suffix deliberately does not, so a
 *   stamp class that moves does not orphan the rows already queued. A stamp
 *   outside the list is neither written nor read back, and a
 *   `X-Message-Stamp-<FQCN>` key is an unknown key like any other. Every stamp
 *   is rebuilt through its own constructor from validated primitives.
 *
 * **Every** `decode()` failure is a {@see MessageDecodingFailedException}: an
 * unreadable row is a poison message. Throwing anything else would escape the
 * worker run and kill the process, which meets the same row again on the next
 * claim (framework#108). The original error is kept as `previous`, and the
 * raw row is not attached.
 *
 * @api
 */
final class CommandSerializer implements SerializerInterface
{
    private const string STAMP_HEADER_PREFIX = 'X-Message-Stamp-';

    /**
     * A PHP class name: namespace separators and identifier characters only.
     * Anything else (dots, slashes, NUL, whitespace) never reaches the
     * autoloader.
     */
    private const string CLASS_NAME_PATTERN = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/';

    /**
     * The closed list, keyed by stamp class, with the stable alias each one is
     * written under. Single source of truth: a class absent from this map is
     * not serialized and not read back.
     *
     * @var array<class-string<StampInterface>, string>
     */
    private const array STAMP_ALIASES = [
        RedeliveryStamp::class => 'redelivery',
        DelayStamp::class => 'delay',
        ErrorDetailsStamp::class => 'error-details',
        SentToFailureTransportStamp::class => 'sent-to-failure-transport',
        TransportNamesStamp::class => 'transport-names',
        BusNameStamp::class => 'bus-name',
        UserContextStamp::class => 'user-context',
        FirstDispatchStamp::class => 'first-dispatch',
        RequestIdStamp::class => 'request-id',
        TurnStamp::class => 'turn',
        HandledStamp::class => 'handled',
    ];

    /**
     * @param array<string, mixed> $encodedEnvelope
     *
     * @throws MessageDecodingFailedException on every failure, so the row is
     *                                        treated as a poison message instead of killing the worker
     */
    public function decode(array $encodedEnvelope): Envelope
    {
        $headers = $encodedEnvelope['headers'] ?? null;
        $type = is_array($headers) ? ($headers['type'] ?? null) : null;
        $body = $encodedEnvelope['body'] ?? null;

        if (!is_array($headers) || !is_string($type) || !$this->isCommandClass($type) || !is_string($body)) {
            throw $this->undecodable('CommandSerializer cannot decode the envelope: missing or invalid type/body.');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw $this->undecodable('CommandSerializer could not parse the envelope body as JSON.', $jsonException);
        }

        if (!is_array($decoded)) {
            throw $this->undecodable('CommandSerializer decoded a non-array command payload.');
        }

        $payload = [];
        foreach ($decoded as $key => $value) {
            $payload[(string) $key] = $value;
        }

        try {
            $stamps = $this->decodeStamps($headers);
        } catch (Throwable $throwable) {
            throw $this->undecodable('CommandSerializer could not decode the envelope stamp headers.', $throwable);
        }

        // fromPayload() is the command's own contract: a row written by an older
        // release, or by a command whose payload shape has since changed, fails
        // here. That is still an unreadable row, not a transient failure.
        try {
            $command = $type::fromPayload($payload);
        } catch (Throwable $throwable) {
            throw $this->undecodable(sprintf('CommandSerializer could not rebuild %s from its payload.', $type), $throwable);
        }

        return new Envelope($command, $stamps);
    }

    /**
     * @return array<string, mixed>
     */
    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();

        if ($message instanceof MessageDecodingFailedException && property_exists($message, 'encodedEnvelope')) {
            return $this->encodeDecodingFailure($envelope, $message);
        }

        if (!$message instanceof CommandInterface) {
            throw new MiddagInfrastructureException(sprintf(
                'CommandSerializer only encodes %s, got %s.',
                CommandInterface::class,
                $message::class,
            ));
        }

        return [
            'body' => json_encode($message->toPayload(), JSON_THROW_ON_ERROR),
            'headers' => ['type' => $message::class, ...$this->encodeStamps($envelope)],
        ];
    }

    /**
     * Symfony 8.1 hands an undecodable row to the failure transport as an
     * envelope whose message is the {@see MessageDecodingFailedException}
     * carrying the encoded envelope as it was read. The row cannot be decoded,
     * but it must reach the failure transport, so the body is copied as a
     * string and never decoded or instantiated, and the headers (`type` and
     * `Content-Type` included) are re-emitted as read, with the stamps of the
     * list written over them. Header values that are not strings are dropped.
     *
     * A failure that carries no string body is sent with an empty body: it
     * still reaches the failure transport, and decodes as unreadable there too.
     *
     * @return array<string, mixed>
     */
    private function encodeDecodingFailure(Envelope $envelope, MessageDecodingFailedException $failure): array
    {
        // Only 8.1 has the property; the caller checked for it.
        $original = get_object_vars($failure)['encodedEnvelope'] ?? [];
        $original = is_array($original) ? $original : [];

        $body = is_string($original['body'] ?? null) ? $original['body'] : '';
        $originalHeaders = [];

        if (is_array($original['headers'] ?? null)) {
            foreach ($original['headers'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $originalHeaders[$name] = $value;
                }
            }
        }

        // The stamps of the envelope win over the same alias read from the row.
        return [
            'body' => $body,
            'headers' => $this->encodeStamps($envelope) + $originalHeaders,
        ];
    }

    /**
     * True for a well-formed class name that loads and is a command.
     *
     * @phpstan-assert-if-true class-string<CommandInterface> $type
     */
    private function isCommandClass(string $type): bool
    {
        return 1 === preg_match(self::CLASS_NAME_PATTERN, $type)
            && is_subclass_of($type, CommandInterface::class);
    }

    /**
     * Writes each stamp of the list under its stable alias.
     *
     * @return array<string, string>
     */
    private function encodeStamps(Envelope $envelope): array
    {
        $headers = [];

        foreach ($envelope->all() as $stampClass => $stamps) {
            $alias = self::STAMP_ALIASES[$stampClass] ?? null;

            if ($alias === null) {
                continue;
            }

            // Only the last failure is written: each one before it is in the
            // log, and a stamp read from an older row can hold raw text.
            if ($stampClass === ErrorDetailsStamp::class) {
                $stamps = array_slice($stamps, -1);
            }

            // The last one is the one that counts.
            if ($stampClass === FirstDispatchStamp::class) {
                $stamps = array_slice($stamps, -1);
            }

            $headers[self::STAMP_HEADER_PREFIX . $alias] = json_encode(
                array_map(fn (StampInterface $stamp): array => $this->stampToArray($stamp), $stamps),
                JSON_THROW_ON_ERROR,
            );
        }

        return $headers;
    }

    /**
     * Reads each stamp of the list from its alias key. A key outside the list,
     * a FQCN key included, is ignored.
     *
     * @param array<array-key, mixed> $headers
     *
     * @return list<StampInterface>
     */
    private function decodeStamps(array $headers): array
    {
        $stamps = [];

        // List order, not header order, so the result does not depend on how a
        // transport happened to store its header map.
        foreach (self::STAMP_ALIASES as $stampClass => $alias) {
            $value = $headers[self::STAMP_HEADER_PREFIX . $alias] ?? null;

            if (!is_string($value)) {
                continue;
            }

            $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);

            if (!is_array($decoded)) {
                continue;
            }

            foreach ($decoded as $stampData) {
                if (!is_array($stampData)) {
                    continue;
                }

                // It says where the work came from, and is no reason to lose the work.
                if ($stampClass === RequestIdStamp::class && !RequestId::isValid($stampData['id'] ?? null)) {
                    continue;
                }

                // The same: the turn of the next run ends by its time.
                if ($stampClass === TurnStamp::class && !TurnStamp::from($stampData['id'] ?? null, $stampData['number'] ?? null) instanceof TurnStamp) {
                    continue;
                }

                // @var array<string, mixed> $stampData
                $stamps[] = $this->arrayToStamp($stampClass, $stampData);
            }
        }

        return $stamps;
    }

    /**
     * @return array<string, mixed>
     */
    private function stampToArray(StampInterface $stamp): array
    {
        return match (true) {
            $stamp instanceof RedeliveryStamp => [
                'retryCount' => $stamp->getRetryCount(),
                'redeliveredAt' => $stamp->getRedeliveredAt()->format(DATE_ATOM),
            ],
            $stamp instanceof DelayStamp => [
                // delayUntil() of a past time gives a negative delay; it means "now", and decode() stays strict.
                'delay' => max(0, $stamp->getDelay()),
            ],
            // No FlattenException: a trace holds file paths and call arguments.
            $stamp instanceof ErrorDetailsStamp => [
                'exceptionClass' => $stamp->getExceptionClass(),
                'exceptionCode' => $stamp->getExceptionCode(),
                'exceptionMessage' => $stamp->getExceptionMessage(),
            ],
            $stamp instanceof SentToFailureTransportStamp => [
                'originalReceiverName' => $stamp->getOriginalReceiverName(),
            ],
            $stamp instanceof TransportNamesStamp => [
                'transportNames' => $stamp->getTransportNames(),
            ],
            $stamp instanceof BusNameStamp => [
                'busName' => $stamp->getBusName(),
            ],
            $stamp instanceof UserContextStamp => ['userId' => $stamp->getUserId()] + $this->impersonationToArray($stamp->getImpersonation()),
            $stamp instanceof FirstDispatchStamp => ['at' => $stamp->at()],
            $stamp instanceof RequestIdStamp => ['id' => $stamp->id()],
            $stamp instanceof TurnStamp => ['id' => $stamp->id, 'number' => $stamp->number],
            // The handler result is for a synchronous caller; a retry only needs
            // the names of the handlers that already ran.
            $stamp instanceof HandledStamp => [
                'handlerName' => $stamp->getHandlerName(),
            ],
            default => throw new MiddagInfrastructureException(sprintf(
                'CommandSerializer has no encoding rule for listed stamp %s.',
                $stamp::class,
            )),
        };
    }

    /**
     * @param class-string<StampInterface> $stampClass
     * @param array<string, mixed>         $data
     */
    private function arrayToStamp(string $stampClass, array $data): StampInterface
    {
        return match ($stampClass) {
            RedeliveryStamp::class => new RedeliveryStamp(
                $this->nonNegativeInt($data['retryCount'] ?? null, 'retryCount'),
                isset($data['redeliveredAt'])
                    ? new DateTimeImmutable($this->string($data['redeliveredAt'], 'redeliveredAt'))
                    : null,
            ),
            DelayStamp::class => new DelayStamp($this->nonNegativeInt($data['delay'] ?? null, 'delay')),
            ErrorDetailsStamp::class => new ErrorDetailsStamp(
                $this->string($data['exceptionClass'] ?? null, 'exceptionClass'),
                $this->intOrString($data['exceptionCode'] ?? null, 'exceptionCode'),
                $this->string($data['exceptionMessage'] ?? null, 'exceptionMessage'),
            ),
            SentToFailureTransportStamp::class => new SentToFailureTransportStamp(
                $this->nonEmptyString($data['originalReceiverName'] ?? null, 'originalReceiverName'),
            ),
            TransportNamesStamp::class => new TransportNamesStamp($this->transportNames($data['transportNames'] ?? null)),
            BusNameStamp::class => new BusNameStamp($this->nonEmptyString($data['busName'] ?? null, 'busName')),
            UserContextStamp::class => new UserContextStamp(
                $this->decodeUserId($data['userId'] ?? null),
                $this->decodeImpersonation($data),
            ),
            FirstDispatchStamp::class => new FirstDispatchStamp($this->nonNegativeInt($data['at'] ?? null, 'at')),
            RequestIdStamp::class => new RequestIdStamp($this->nonEmptyString($data['id'] ?? null, 'id')),
            TurnStamp::class => new TurnStamp($this->nonEmptyString($data['id'] ?? null, 'id'), $this->nonEmptyString($data['number'] ?? null, 'number')),
            HandledStamp::class => new HandledStamp(null, $this->nonEmptyString($data['handlerName'] ?? null, 'handlerName')),
            default => throw new MiddagInfrastructureException(sprintf(
                'CommandSerializer has no decoding rule for listed stamp %s.',
                $stampClass,
            )),
        };
    }

    /**
     * The user id of a stamp, kept as read: null, an integer or a non-empty
     * string. A numeric string stays a string; nothing is cast.
     */
    private function decodeUserId(mixed $userId): int|string|null
    {
        if (null === $userId || is_int($userId) || (is_string($userId) && '' !== $userId)) {
            return $userId;
        }

        throw new MiddagInfrastructureException(sprintf(
            'The user context id of a command must be null, an integer or a non-empty string, %s given.',
            get_debug_type($userId),
        ));
    }

    /**
     * Nothing is written when nobody acts as another person, so the row of
     * most messages is the one of the versions before.
     *
     * @return array<string, mixed>
     */
    private function impersonationToArray(?Impersonation $impersonation): array
    {
        return $impersonation instanceof Impersonation ? ['actorId' => $impersonation->actorId, 'limit' => $impersonation->limit] : [];
    }

    /**
     * A row that names who acts and does not say the limit, or says one that
     * is not made of identifiers, is refused: the work never runs without it.
     *
     * @param array<string, mixed> $data
     */
    private function decodeImpersonation(array $data): ?Impersonation
    {
        if (!array_key_exists('actorId', $data) && !array_key_exists('limit', $data)) {
            return null;
        }

        $limit = $data['limit'] ?? null;

        if (!is_array($limit)) {
            throw $this->invalidField('limit', 'an array', $limit);
        }

        return new Impersonation($this->intOrString($data['actorId'] ?? null, 'actorId'), $limit);
    }

    private function nonNegativeInt(mixed $value, string $field): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        throw $this->invalidField($field, 'a non-negative integer', $value);
    }

    private function string(mixed $value, string $field): string
    {
        if (is_string($value)) {
            return $value;
        }

        throw $this->invalidField($field, 'a string', $value);
    }

    private function nonEmptyString(mixed $value, string $field): string
    {
        if (is_string($value) && '' !== $value) {
            return $value;
        }

        throw $this->invalidField($field, 'a non-empty string', $value);
    }

    private function intOrString(mixed $value, string $field): int|string
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw $this->invalidField($field, 'an integer or a string', $value);
    }

    /**
     * @return non-empty-list<string>
     */
    private function transportNames(mixed $value): array
    {
        if (!is_array($value) || [] === $value || !array_is_list($value)) {
            throw $this->invalidField('transportNames', 'a non-empty list of strings', $value);
        }

        $names = [];
        foreach ($value as $name) {
            $names[] = $this->nonEmptyString($name, 'transportNames');
        }

        return $names;
    }

    private function invalidField(string $field, string $expected, mixed $value): MiddagInfrastructureException
    {
        return new MiddagInfrastructureException(sprintf(
            'The stamp field "%s" must be %s, %s given.',
            $field,
            $expected,
            get_debug_type($value),
        ));
    }

    /**
     * The single exit for a failed decode.
     *
     * The raw row is deliberately not passed on: the exception's
     * `encodedEnvelope` argument only exists from symfony/messenger 8.1, and
     * this package supports `^7.4 || ^8.1`, where 7.4 takes the plain
     * three-argument shape. The message plus `previous` carry the cause, and a
     * stored payload stays out of whatever logs the exception.
     */
    private function undecodable(string $message, ?Throwable $previous = null): MessageDecodingFailedException
    {
        return new MessageDecodingFailedException($message, 0, $previous);
    }
}

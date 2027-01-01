<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Redactor;

use BackedEnum;
use Error;
use Exception;
use JsonSerializable;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\UnreadableValue;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * Gives the log a context whose texts went through {@see SecretTextRedactor}:
 * each string in it, and the message of each throwable and of its previous ones.
 * An e-mail address and a phone leave the message of a throwable too, and what an
 * object says of itself as a text, because neither has a name to be hidden by.
 *
 * The throwable of the application is never changed: a caller can still catch
 * it, read it or show it. When a message holds a secret, the log gets a copy of
 * the same class, code, file, line and trace; when none does, the same object.
 *
 * @internal
 */
final readonly class ThrowableTextRedactor
{
    /** In the place of an object, inside itself. */
    public const string CIRCULAR = '[circular]';

    private const string STREAM = '[stream]';

    private SecretTextRedactor $text;

    public function __construct(private SecretRedactorInterface $redactor)
    {
        $this->text = new SecretTextRedactor($redactor);
    }

    /**
     * @param mixed[] $context
     *
     * @return mixed[] the context with each string and each throwable in it redacted, at any depth, and
     *                 each object that holds a secret replaced by what a writer would read of it, redacted
     */
    public function redactContext(array $context): array
    {
        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $context[$key] = $this->redact($value);
            } elseif (is_string($value)) {
                $context[$key] = $this->text->redact($value);
            } elseif (is_array($value)) {
                $context[$key] = $this->redactContext($value);
            } elseif (is_object($value)) {
                $context[$key] = $this->redactObject($value);
            }
        }

        return $context;
    }

    public function redact(Throwable $throwable): Throwable
    {
        $chain = [];

        for ($current = $throwable; $current instanceof Throwable && !isset($chain[spl_object_id($current)]); $current = $current->getPrevious()) {
            $chain[spl_object_id($current)] = $current;
        }

        $previous = null;
        $changed = false;

        // From the first cause up, so each copy receives the one before it.
        foreach (array_reverse($chain) as $link) {
            $message = $this->text->redactMessage($link->getMessage());
            $changed = $changed || $message !== $link->getMessage();
            $previous = $changed ? $this->copy($link, $message, $previous) : $link;
        }

        return $previous;
    }

    /**
     * A writer reads an object through JSON or as a text, so both are read
     * here. An object with nothing to hide goes on as it is.
     */
    private function redactObject(object $value): mixed
    {
        // What carries a body is never read, here or by the writer: reading it
        // moves it, its owner would find nothing left, and the whole body would
        // be in the log.
        if ($value instanceof StreamInterface || ($value instanceof MessageInterface && $value instanceof Stringable)) {
            return self::STREAM;
        }

        try {
            $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);

            // JSON would write null where the object holds itself.
            if (json_last_error() === JSON_ERROR_RECURSION) {
                return $this->redactContext($this->redactor->redact(['object' => self::withoutCircle($value)]))['object'];
            }

            $data = $encoded === false ? null : json_decode($encoded, true);
            $text = $value instanceof Stringable ? (string) $value : null;
        } catch (Throwable) {
            return UnreadableValue::MARKER;
        }

        // Under one name, so that a text or a list is read the same way.
        $read = ['object' => $data];
        $redacted = $this->redactContext($this->redactor->redact($read));

        if ($redacted !== $read) {
            return $redacted['object'];
        }

        if ($text === null) {
            return $value;
        }

        $hidden = $this->text->redactMessage($text);

        return $hidden === $text ? $value : $hidden;
    }

    /**
     * What JSON reads of an object, with a mark in the place of each object that
     * is already being read.
     *
     * @param array<int, true> $open the objects that are being read, from the outside in
     */
    private static function withoutCircle(mixed $value, array $open = []): mixed
    {
        if (is_object($value)) {
            $id = spl_object_id($value);

            if (isset($open[$id])) {
                return self::CIRCULAR;
            }

            $open[$id] = true;
            $value = match (true) {
                $value instanceof JsonSerializable => $value->jsonSerialize(),
                $value instanceof BackedEnum => $value->value,
                default => EndlessList::end(get_object_vars($value)),
            };

            if (is_object($value)) {
                return self::withoutCircle($value, $open);
            }
        }

        return is_array($value) ? array_map(static fn (mixed $each): mixed => self::withoutCircle($each, $open), $value) : $value;
    }

    private function copy(Throwable $throwable, string $message, ?Throwable $previous): Throwable
    {
        try {
            $copy = (new ReflectionClass($throwable))->newInstanceWithoutConstructor();

            for ($class = new ReflectionClass($throwable); $class instanceof ReflectionClass; $class = $class->getParentClass()) {
                foreach ($class->getProperties() as $property) {
                    if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class->getName() || !$property->isInitialized($throwable)) {
                        continue;
                    }

                    $value = $property->getValue($throwable);
                    // A SoapFault, for one, keeps its message a second time.
                    $property->setValue($copy, $value === $throwable->getMessage() ? $message : $value);
                }
            }

            (new ReflectionProperty($throwable instanceof Exception ? Exception::class : Error::class, 'previous'))->setValue($copy, $previous);

            return $copy;
        } catch (Throwable) {
            // A class that cannot be copied is named in the text: the log never gets the secret.
            return new RuntimeException(sprintf('%s: %s (%s:%d)', $throwable::class, $message, $throwable->getFile(), $throwable->getLine()), 0, $previous);
        }
    }
}

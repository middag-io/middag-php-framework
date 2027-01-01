<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Observability;

use InvalidArgumentException;

/**
 * The id of what the process does now: of the request being served, or of the
 * message a worker handles, which keeps the id of the request that sent it.
 *
 * One service for each container. The listeners of the kernel and of the worker
 * write it; the log, the queue and the HTTP client read it, and so can the
 * application, to show it on a page of error. It is always an id of ours: the
 * one that another system sent stays beside it, in {@see self::external()}.
 *
 * @api
 */
final class RequestId
{
    /** The header of the answer, and of the call to another system. */
    public const string HEADER = 'X-Request-Id';

    /** What an id from outside may be: enough for a UUID, and nothing that writes a second line or field. */
    private const string PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    private ?string $current = null;

    private ?string $external = null;

    /**
     * The id, or null outside a request and outside a message, as in a command.
     */
    public function current(): ?string
    {
        return $this->current;
    }

    /**
     * The id that a system we trust sent with the request, or null.
     */
    public function external(): ?string
    {
        return $this->external;
    }

    /**
     * Says the id from here on; null for none. An entry point that is not the
     * kernel or the worker calls it when its work begins, and again when it ends.
     *
     * @throws InvalidArgumentException when one of the two is not a valid id
     */
    public function set(?string $id, ?string $external = null): void
    {
        foreach ([$id, $external] as $value) {
            if ($value !== null && !self::isValid($value)) {
                throw new InvalidArgumentException('The id of a request has 1 to 64 characters: letters, digits, dot, underscore and hyphen.');
            }
        }

        $this->current = $id;
        $this->external = $external;
    }

    /**
     * 32 lowercase hexadecimal digits, and never all of them zero: the form that a
     * trace of the W3C takes as its id.
     */
    public static function generate(): string
    {
        do {
            $bytes = random_bytes(16);
        } while ($bytes === str_repeat("\0", 16));

        return bin2hex($bytes);
    }

    /**
     * Whether a value from outside may be used as an id: its length and its characters.
     */
    public static function isValid(mixed $id): bool
    {
        return is_string($id) && preg_match(self::PATTERN, $id) === 1;
    }
}

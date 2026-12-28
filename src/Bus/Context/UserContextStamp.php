<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Context;

use InvalidArgumentException;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Principal identifier carried with a command across a persistent transport.
 *
 * The identifier is an integer or a string (a UUID, for example); the stamp
 * keeps the type it was given and never casts it. Hosts may opt into applying
 * this context while consuming a command. The framework only carries the
 * identifier; it does not impose host policy. A consumer that needs an
 * integer converts it.
 *
 * While a person acts as another one, the identifier is the one of the other
 * person, and the {@see Impersonation} beside it says who acts and the limit of
 * the entry. The host that runs the message applies that limit, and refuses the
 * message when it cannot rebuild it: it never runs without the limit.
 *
 * @api
 */
final readonly class UserContextStamp implements StampInterface
{
    public function __construct(
        private int|string|null $userId,
        private ?Impersonation $impersonation = null,
    ) {
        if ('' === $userId) {
            throw new InvalidArgumentException('A user context id must be null, an integer or a non-empty string.');
        }

        if (null === $userId && $impersonation instanceof Impersonation) {
            throw new InvalidArgumentException('Nobody acts as another person with no id of that person.');
        }
    }

    public function getUserId(): int|string|null
    {
        return $this->userId;
    }

    public function getImpersonation(): ?Impersonation
    {
        // PHP's serializer builds the object with no constructor, so a stamp queued
        // before this part existed has none.
        return $this->impersonation ?? null;
    }
}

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
 * @api
 */
final readonly class UserContextStamp implements StampInterface
{
    public function __construct(private int|string|null $userId)
    {
        if ('' === $userId) {
            throw new InvalidArgumentException('A user context id must be null, an integer or a non-empty string.');
        }
    }

    public function getUserId(): int|string|null
    {
        return $this->userId;
    }
}

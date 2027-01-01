<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The turn that a queued run of a recurring command has ({@see QueuedTurns}):
 * which declaration, and which of its runs. Only the run with the number that is
 * kept gives the turn back.
 *
 * @internal
 */
final readonly class TurnStamp implements StampInterface
{
    public function __construct(public string $id, public string $number) {}

    /**
     * Null when the two are not what {@see QueuedTurns} writes.
     */
    public static function from(mixed $id, mixed $number): ?self
    {
        return is_string($id) && is_string($number) && preg_match('/^[0-9a-f]{8}$/D', $id) && preg_match('/^[0-9a-f]{16}$/D', $number)
            ? new self($id, $number)
            : null;
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Middleware;

use Middag\Framework\Bus\Context\UserContextStamp;

/**
 * The user context of the handling in progress in this process, one frame per
 * handling, shared by every bus (FW-008, "Who stamps the user context").
 *
 * {@see UserContextMiddleware} opens a frame while a received envelope, or a
 * dispatch with an explicit {@see UserContextStamp},
 * is handled, and closes it in a `finally`. A dispatch made inside a frame
 * inherits its user id instead of asking the resolver. One service holds the
 * frames, so a handler that dispatches on another bus still inherits.
 *
 * @internal
 */
final class UserContextFrame
{
    /** @var list<null|int|string> */
    private array $frames = [];

    public function open(int|string|null $userId): void
    {
        $this->frames[] = $userId;
    }

    public function close(): void
    {
        array_pop($this->frames);
    }

    public function isOpen(): bool
    {
        return [] !== $this->frames;
    }

    /**
     * The user id of the innermost frame; null when that frame has none, or when no frame is open.
     */
    public function current(): int|string|null
    {
        return [] === $this->frames ? null : $this->frames[array_key_last($this->frames)];
    }
}

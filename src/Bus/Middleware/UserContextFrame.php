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
 * inherits its context instead of asking the resolver. One service holds the
 * frames, so a handler that dispatches on another bus still inherits.
 *
 * @internal
 */
final class UserContextFrame
{
    /** @var list<null|UserContextStamp> */
    private array $frames = [];

    /**
     * @param null|UserContextStamp $context null for a handling with no stamp: it has no user
     */
    public function open(?UserContextStamp $context): void
    {
        $this->frames[] = $context;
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
     * The context of the innermost frame, to give to a dispatch made inside it; with no user when that frame has none, or when no frame is open.
     */
    public function current(): UserContextStamp
    {
        return ([] === $this->frames ? null : $this->frames[array_key_last($this->frames)]) ?? new UserContextStamp(null);
    }
}

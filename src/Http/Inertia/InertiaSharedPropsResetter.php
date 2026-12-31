<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Inertia;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Flushes the Inertia shared props when the request ends (`kernel.reset`).
 *
 * It flushes only when the {@see InertiaRequestListener} of its own kernel
 * wrote in the current request. In any other case it does nothing, so the
 * reset of a plugin that did not serve the request never clears the shared
 * props of the one that did.
 *
 * @internal
 */
final readonly class InertiaSharedPropsResetter implements ResetInterface
{
    public function __construct(
        private InertiaRequestListener $listener,
    ) {}

    public function reset(): void
    {
        if (!$this->listener->hasRecorded()) {
            return;
        }

        InertiaManager::flush();
        $this->listener->forget();
    }
}

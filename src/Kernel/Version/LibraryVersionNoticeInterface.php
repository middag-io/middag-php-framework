<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Version;

/**
 * The channel through which {@see LibraryVersionGuard} reports a result to the
 * site administrator.
 *
 * A host adapter implements it: it stores the result under its fingerprint
 * and shows it only to an administrator. The storage, the screen and the
 * cleanup of solved results belong to the adapter, not to the framework.
 *
 * @api
 */
interface LibraryVersionNoticeInterface
{
    /**
     * Records the result and returns true when its fingerprint was not
     * recorded yet; the guard logs the result only then. When the channel
     * cannot record (a failing store), it returns true once per process and
     * false afterwards.
     */
    public function notify(LibraryVersionMismatch $mismatch): bool;
}

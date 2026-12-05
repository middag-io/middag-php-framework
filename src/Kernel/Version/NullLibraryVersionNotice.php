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
 * The notice channel of the standalone composition: it shows nothing and
 * returns true once per fingerprint and process. A host composition passes the
 * adapter's channel instead.
 *
 * @api
 */
final class NullLibraryVersionNotice implements LibraryVersionNoticeInterface
{
    /** @var array<string, true> */
    private array $seen = [];

    public function notify(LibraryVersionMismatch $mismatch): bool
    {
        $fingerprint = $mismatch->fingerprint();

        if (isset($this->seen[$fingerprint])) {
            return false;
        }

        $this->seen[$fingerprint] = true;

        return true;
    }
}

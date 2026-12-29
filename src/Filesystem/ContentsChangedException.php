<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Filesystem;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;

/**
 * The failure of {@see FilesystemInterface::write()} when the store gives back
 * other contents than the ones it was given to write. The disk or the network
 * changed them, so the store is what somebody has to look at.
 *
 * A file that was there is as it was, except in a folder that accepts no new file
 * and whose risk the application accepted, and in a store of Flysystem, where the
 * other contents stay in its place and the message says so. `getErrorCode()` is `contents_changed`.
 * The status is 500, so the answer to a client keeps the code `server_error`.
 *
 * @api
 */
final class ContentsChangedException extends MiddagInfrastructureException
{
    public const string CONTENTS_CHANGED = 'contents_changed';

    /**
     * @param bool $staysInPlace whether the file with the other contents is where it was written
     */
    public function __construct(bool $staysInPlace = false)
    {
        parent::__construct('What the store gives back is not what was written: the SHA-256 is another.' . ($staysInPlace ? ' The file stays in its place: remove it, or write it again.' : ''));
    }

    public function getErrorCode(): string
    {
        return self::CONTENTS_CHANGED;
    }
}

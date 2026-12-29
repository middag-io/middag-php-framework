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

use InvalidArgumentException;
use Middag\Framework\Exception\MiddagDomainException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;

/**
 * The refusal of {@see FilesystemInterface::write()} when the contents are not
 * the ones whose SHA-256 the call gave. Nothing was written, and a file that was
 * there is as it was.
 *
 * The code is `digest_mismatch`, with 400: what arrived is not what was sent, so
 * who sent it sends it again.
 *
 * @api
 */
final class DigestMismatchException extends MiddagDomainException
{
    public const string DIGEST_MISMATCH = 'digest_mismatch';

    /**
     * Check the contents before they are written. Every implementation of
     * {@see FilesystemInterface::write()} calls this first.
     *
     * @param null|string $sha256 the SHA-256 in 64 hexadecimal digits, in lower or upper case; null checks nothing
     *
     * @throws self                     when the contents have another digest
     * @throws InvalidArgumentException when the text is not a SHA-256
     */
    public static function check(string $contents, ?string $sha256): void
    {
        if ($sha256 === null) {
            return;
        }

        if (preg_match('/^[0-9a-f]{64}$/Di', $sha256) !== 1) {
            throw new InvalidArgumentException('The SHA-256 of the contents is a text of 64 hexadecimal digits.');
        }

        if (!hash_equals(strtolower($sha256), hash('sha256', $contents))) {
            throw new self('The contents are not the ones that were announced: their SHA-256 is another. Nothing was written.');
        }
    }

    public function getErrorCode(): string
    {
        return self::DIGEST_MISMATCH;
    }
}

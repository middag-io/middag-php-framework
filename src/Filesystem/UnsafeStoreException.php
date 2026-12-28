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
 * The refusal of {@see FilesystemInterface::write()} when the store cannot make
 * one of the two promises of a write. Nothing was written.
 *
 * The application changes the store, or accepts the risk by declaring it for
 * that store. `getErrorCode()` says which promise is missing. The status is 500,
 * so the answer to a client keeps the code `server_error`.
 *
 * @api
 */
final class UnsafeStoreException extends MiddagInfrastructureException
{
    /** A write that stops halfway would leave half of a file. */
    public const string NOT_WHOLE = 'store_not_whole';

    /** The store cannot refuse a taken path in the same step that writes it. */
    public const string NOT_IN_ONE_STEP = 'store_not_in_one_step';

    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct($message);
    }

    public static function notWhole(): self
    {
        return new self('The store cannot keep a file whole: its folder accepts no new file, so a write that stops halfway would leave half of the content. Nothing was written. Change the store, or declare that the application accepts the risk.', self::NOT_WHOLE);
    }

    public static function notInOneStep(): self
    {
        return new self('The store cannot refuse a taken path in one step, so two writes at the same instant could lose one. Nothing was written. Change the store, ask to replace, or declare that the application accepts the risk.', self::NOT_IN_ONE_STEP);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

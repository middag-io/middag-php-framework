<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Exception;

use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;

/**
 * The moment does not allow the action: the order is already closed, the file
 * is already there, somebody else changed the record.
 *
 * It is a 409, for a person who may see the thing and could do the action at
 * another moment. The code is `conflict`; a subclass that overrides
 * `getErrorCode()` says why with a code of its own, such as
 * `order_already_paid`. {@see MiddagDomainException} stays the general error of
 * a rule, with 400.
 *
 * @api
 */
#[WithLogLevel(LogLevel::INFO)]
class MiddagConflictException extends MiddagDomainException
{
    public function getStatusCode(): int
    {
        return 409;
    }
}

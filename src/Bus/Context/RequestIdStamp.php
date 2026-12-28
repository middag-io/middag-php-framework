<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Context;

use InvalidArgumentException;
use Middag\Framework\Observability\RequestId;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The id of the request that sent a message, so the lines that its work writes
 * carry the same one ({@see RequestId}). A transport keeps it across every
 * redelivery and every retry.
 *
 * @api
 */
final readonly class RequestIdStamp implements StampInterface
{
    public function __construct(private string $id)
    {
        if (!RequestId::isValid($id)) {
            throw new InvalidArgumentException('The id of a request has 1 to 64 characters: letters, digits, dot, underscore and hyphen.');
        }
    }

    public function id(): string
    {
        return $this->id;
    }
}

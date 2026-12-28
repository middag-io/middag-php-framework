<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use Middag\Framework\Bus\Enum\OnLost;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * The end of a lost delivery whose type declares {@see OnLost::Hold}: nobody
 * knows whether the work ran, so it goes to the failure transport with no other
 * attempt, and a person decides. Its class is what `messenger:failed:show`
 * prints for the message.
 *
 * @internal thrown by {@see RejectLostDeliveryMiddleware}
 */
final class HeldDeliveryException extends MiddagInfrastructureException implements UnrecoverableExceptionInterface
{
    public function __construct()
    {
        parent::__construct('The delivery was lost and the work may have run. Its type waits for a person: check the effect, and then retry the message or remove it.');
    }
}

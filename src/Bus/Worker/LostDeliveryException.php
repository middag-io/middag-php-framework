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

use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Exception\MiddagInfrastructureException;

/**
 * The failure of an attempt whose worker never answered. Its class is what
 * `messenger:failed:show` prints for the message.
 *
 * @internal thrown by {@see RejectLostDeliveryMiddleware}
 */
final class LostDeliveryException extends MiddagInfrastructureException
{
    public function __construct()
    {
        parent::__construct('The worker that took this message did not finish it: it stopped, or it took longer than the redeliver_timeout of the transport. The work may have run. The lost delivery counts as a failed attempt.');
    }
}

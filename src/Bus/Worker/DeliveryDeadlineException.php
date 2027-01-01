<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use Middag\Framework\Bus\DeliveryPolicy;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * The end of work whose total time is over ({@see DeliveryPolicy}): it goes to
 * the failure transport, and does not start again by itself.
 *
 * @internal thrown by {@see RejectLostDeliveryMiddleware}
 */
final class DeliveryDeadlineException extends MiddagInfrastructureException implements UnrecoverableExceptionInterface
{
    public function __construct(int $deadlineSeconds)
    {
        parent::__construct(sprintf('The total time of this work, %d s from its first dispatch, is over. It does not start again by itself.', $deadlineSeconds));
    }
}

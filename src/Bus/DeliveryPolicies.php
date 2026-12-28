<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus;

use Middag\Framework\Bus\Attribute\Delivery;

/**
 * The {@see DeliveryPolicy} of each type in this application: what the
 * application declared, and then what the type says.
 *
 * It is a service of the container, so whoever delivers a message (the
 * middleware of the framework, the queue of a host) reads the same answer.
 *
 * @api
 */
final readonly class DeliveryPolicies
{
    /**
     * @param array<class-string, Delivery> $declared what the application says, by class
     */
    public function __construct(private array $declared = []) {}

    /**
     * @param class-string|object $message the message, or its class
     */
    public function of(object|string $message): DeliveryPolicy
    {
        return DeliveryPolicy::of($message, $this->declared);
    }
}

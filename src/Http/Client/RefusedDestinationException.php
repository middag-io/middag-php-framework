<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Http\HttpClientFactory;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Marks a refusal of {@see GuardedHttpClient} that happens once the call has
 * started: a redirect, or the address the transport connected to. The refusal
 * itself is the previous exception.
 *
 * It tells a decision, which the same request meets again, from a failure of the
 * network, which a retry may cure. {@see FinalRefusalRetryStrategy} reads it.
 * Symfony wraps what is thrown there in its own `TransportException`, so that is
 * still what the caller of {@see HttpClientFactory::create()} catches.
 *
 * @internal
 */
final class RefusedDestinationException extends MiddagInfrastructureException implements TransportExceptionInterface
{
    public function __construct(TransportExceptionInterface $refusal)
    {
        parent::__construct($refusal->getMessage(), 0, $refusal);
    }
}

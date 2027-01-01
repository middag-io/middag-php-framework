<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The answer passed the limit of size of the call, and the client stopped
 * reading it. {@see FinalRefusalRetryStrategy} does not ask for it again.
 *
 * @internal
 */
final class AnswerTooLargeException extends MiddagInfrastructureException implements TransportExceptionInterface {}

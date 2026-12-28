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
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * A write left, and no answer came: the other system may have done it, and
 * nobody here knows. It is not a failure, and doing it again may do it twice.
 *
 * It is told apart from a write that did not arrive (a refused connection, a
 * name that does not resolve, a certificate that is not accepted), and from a
 * read, which changes nothing. An answer whose status arrived is an answer, also
 * when it is a 500 or when its content was cut.
 *
 * Symfony wraps what a client throws while it waits, so the caller catches the
 * `TransportExceptionInterface` it always did, and asks:
 *
 * ```php
 * try {
 *     $order = $client->request('POST', $url, ['json' => $charge])->toArray();
 * } catch (TransportExceptionInterface $failure) {
 *     if (UnknownOutcomeException::isCauseOf($failure)) {
 *         // Nobody knows: ask the other system before you repeat.
 *     }
 * }
 * ```
 *
 * @api
 */
final class UnknownOutcomeException extends MiddagInfrastructureException implements TransportExceptionInterface
{
    public function __construct(TransportExceptionInterface $failure)
    {
        parent::__construct($failure->getMessage(), 0, $failure);
    }

    /**
     * Whether the failure leaves the outcome unknown: it is this exception, or
     * has it among the previous ones.
     */
    public static function isCauseOf(Throwable $failure): bool
    {
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return true;
            }
        }

        return false;
    }
}

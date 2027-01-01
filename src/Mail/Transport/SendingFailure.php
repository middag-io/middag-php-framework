<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail\Transport;

use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * An error of sending with a text of ours. What the other side wrote stays in
 * `getDebug()`, for who asks. The class of Symfony and the code stay the same.
 *
 * @internal
 */
final class SendingFailure
{
    public static function of(TransportExceptionInterface $failure): TransportExceptionInterface
    {
        if ($failure instanceof UnexpectedResponseException) {
            $ours = new UnexpectedResponseException('The mail server did not take the message. ' . self::answerOf($failure), $failure->getCode());
        } elseif ($failure instanceof HttpTransportException) {
            $status = self::statusOf($failure);
            $ours = new HttpTransportException(
                null === $status ? 'The mail service gave no answer.' : \sprintf('The mail service did not take the message. It answered %d.', $status),
                $failure->getResponse(),
                (int) $failure->getCode(),
            );
        } else {
            $ours = new TransportException('The message was not sent: the mail transport failed.', (int) $failure->getCode());
        }

        // Not as the previous one: a log and a queue write the whole chain.
        $ours->appendDebug($failure->getDebug());

        if (!str_contains($failure->getDebug(), $failure->getMessage())) {
            $ours->appendDebug($failure->getMessage() . "\n");
        }

        return $ours;
    }

    private static function answerOf(UnexpectedResponseException $failure): string
    {
        // Symfony gives the code 0 to an answer that has none, and to no answer at all.
        if (0 === $failure->getCode()) {
            return str_contains($failure->getMessage(), 'with message') ? 'Its answer has no code.' : 'It left with no answer.';
        }

        $detail = 1 === preg_match('/\b[245]\.\d{1,3}\.\d{1,3}\b/', $failure->getMessage(), $status) ? ' ' . $status[0] : '';

        return \sprintf('It answered %d%s.', $failure->getCode(), $detail);
    }

    private static function statusOf(HttpTransportException $failure): ?int
    {
        try {
            $status = $failure->getResponse()->getStatusCode();
        } catch (Throwable) {
            return null;
        }

        return 0 === $status ? null : $status;
    }
}

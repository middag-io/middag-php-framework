<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail\Transport;

use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * The `null://` transport: it sends nothing, as Symfony's `NullTransport`, and
 * leaves one warning in the log for each message. The line has the id of the
 * message and how many people it was for, and neither an address nor the subject.
 *
 * @internal built by `MailerFactory`
 */
final class DroppingTransport extends AbstractTransport
{
    public function __toString(): string
    {
        return 'null://';
    }

    protected function doSend(SentMessage $message): void
    {
        $this->getLogger()->warning('An e-mail was dropped: no mail server is configured. Message {message_id}, for {recipients} recipient(s).', [
            'message_id' => $message->getMessageId(),
            'recipients' => \count($message->getEnvelope()->getRecipients()),
        ]);
    }
}

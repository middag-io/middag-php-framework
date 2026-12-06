<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ConfiguredApp\src;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * The project's mailer transport: keeps the subjects it sends.
 *
 * @internal
 */
#[Exclude]
final class RecordingTransport extends AbstractTransport
{
    /** @var list<string> */
    public static array $sent = [];

    public function __toString(): string
    {
        return 'recording://';
    }

    protected function doSend(SentMessage $message): void
    {
        self::$sent[] = $message->toString();
    }
}

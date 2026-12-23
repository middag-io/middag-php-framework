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

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;

/**
 * The logger of Symfony's {@see SendFailedMessageForRetryListener} and
 * {@see SendFailedMessageToFailureTransportListener}. The first puts the raw
 * exception text in `error` and the exception itself in `exception`.
 * The text loses its known secrets, and the exception is dropped: a formatter
 * would print its raw text, and {@see FailureDetailsListener} has just logged
 * it, with its trace.
 *
 * @internal
 */
final class FailureLogger extends AbstractLogger
{
    private readonly SecretTextRedactor $text;

    public function __construct(
        private readonly ?LoggerInterface $inner,
        ?SecretRedactorInterface $redactor = null,
    ) {
        $this->text = new SecretTextRedactor($redactor ?? new DefaultSecretRedactor());
    }

    /**
     * @param mixed[] $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        unset($context['exception']);

        if (is_string($context['error'] ?? null)) {
            $context['error'] = mb_scrub($this->text->redact($context['error']), 'UTF-8');
        }

        $this->inner?->log($level, $message, $context);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Processor;

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\EndlessList;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Scrubs sensitive values out of every log record before it reaches the handler,
 * so passwords and tokens never hit disk in plaintext: the value of a sensitive
 * key of the context, and a secret in the text of the message or of a field, as
 * {@see RedactingLogger} does. A secret in the message of a throwable in the
 * context is scrubbed too, in a copy: the throwable of the application is not
 * changed.
 *
 * Delegates the decision of "what is sensitive" to a {@see SecretRedactorInterface}
 * strategy — shipped enabled by default in {@see LoggerFactory}
 * and overridable by binding a different redactor.
 *
 * @api
 */
final readonly class RedactionProcessor implements ProcessorInterface
{
    private SecretTextRedactor $text;

    private ThrowableTextRedactor $throwables;

    public function __construct(
        private SecretRedactorInterface $redactor,
    ) {
        $this->text = new SecretTextRedactor($redactor);
        $this->throwables = new ThrowableTextRedactor($redactor);
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->text->redactMessage($record->message),
            context: $this->throwables->redactContext($this->redactor->redact(EndlessList::end($record->context))),
        );
    }
}

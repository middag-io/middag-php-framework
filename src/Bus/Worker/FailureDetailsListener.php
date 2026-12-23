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
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Throwable;

/**
 * Stands in for Symfony's {@see AddErrorDetailsStampListener}, at the same
 * priority, and keeps the exception text out of the queue (FW-008, Deliberate
 * exceptions).
 *
 * The {@see ErrorDetailsStamp} carries the class and the code of the exception
 * and a fixed message with a reference. The text, the previous exceptions and
 * the trace go to the log under that reference, with the known secrets
 * removed and no argument values. A message keeps its first reference through
 * every retry, so one search finds all its attempts.
 *
 * @internal
 */
final readonly class FailureDetailsListener implements EventSubscriberInterface
{
    private const string MESSAGE = 'message.failed: The message failed. The detail is in the log, under the reference %s.';

    private const string REFERENCE = '/^message\.failed: .* under the reference ([0-9a-f]{12})\.$/D';

    private SecretTextRedactor $text;

    public function __construct(
        private ?LoggerInterface $logger = null,
        ?SecretRedactorInterface $redactor = null,
    ) {
        $this->text = new SecretTextRedactor($redactor ?? new DefaultSecretRedactor());
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $throwable = $event->getThrowable();
        $previous = $envelope->last(ErrorDetailsStamp::class);
        $reference = $this->referenceOf($previous) ?? bin2hex(random_bytes(6));

        // Symfony's own reading of the class and the code; its text and its
        // FlattenException are left behind.
        $details = ErrorDetailsStamp::create($throwable);
        $stamp = new ErrorDetailsStamp($details->getExceptionClass(), $details->getExceptionCode(), sprintf(self::MESSAGE, $reference));

        // Do not append duplicate information, as Symfony does not.
        if (!$previous instanceof ErrorDetailsStamp || !$previous->equals($stamp)) {
            $event->addStamps($stamp);
        }

        try {
            $this->logger?->error('Message {class} failed on transport {transport}, reference {reference}.', [
                'class' => $envelope->getMessage()::class,
                'transport' => $event->getReceiverName(),
                'message_id' => $envelope->last(TransportMessageIdStamp::class)?->getId(),
                'reference' => $reference,
                'exceptions' => $this->describe($throwable),
            ]);
        } catch (Throwable) {
            // Symfony's listener logs nothing here, so a logger or a redactor
            // that fails must not keep the message from its retry.
        }
    }

    public static function getSubscribedEvents(): array
    {
        // Before SendFailedMessageForRetryListener (100), as in Symfony.
        return [WorkerMessageFailedEvent::class => ['onMessageFailed', 200]];
    }

    private function referenceOf(?ErrorDetailsStamp $stamp): ?string
    {
        return $stamp instanceof ErrorDetailsStamp && preg_match(self::REFERENCE, $stamp->getExceptionMessage(), $match) === 1 ? $match[1] : null;
    }

    /**
     * Each exception a handler threw, followed by its previous ones.
     *
     * @return list<array{class: class-string<Throwable>, code: int|string, message: string, at: string, trace: list<string>}>
     */
    private function describe(Throwable $throwable): array
    {
        $described = [];

        for ($current = $throwable; $current instanceof Throwable; $current = $current->getPrevious()) {
            $wrapped = $current instanceof WrappedExceptionsInterface ? $current->getWrappedExceptions() : [];

            // The text of Symfony's own two only repeats the text of what they wrap.
            if ($wrapped === [] || !$current instanceof HandlerFailedException && !$current instanceof DelayedMessageHandlingException) {
                $described[] = $this->describeOne($current);
            }

            if ($wrapped !== []) {
                $previous = $current->getPrevious();

                // In Symfony's two, the previous one is the first of them.
                if ($previous instanceof Throwable && !in_array($previous, $wrapped, true)) {
                    $wrapped[] = $previous;
                }

                return array_merge($described, ...array_values(array_map($this->describe(...), $wrapped)));
            }
        }

        return $described;
    }

    /**
     * @return array{class: class-string<Throwable>, code: int|string, message: string, at: string, trace: list<string>}
     */
    private function describeOne(Throwable $current): array
    {
        return [
            'class' => $current::class,
            'code' => $current->getCode(),
            // A formatter that writes JSON would drop a text that is not UTF-8.
            'message' => mb_scrub($this->text->redact($current->getMessage()), 'UTF-8'),
            'at' => $current->getFile() . ':' . $current->getLine(),
            // No argument values, whatever zend.exception_ignore_args says.
            'trace' => array_map(
                static fn (array $frame): string => ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '() ' . ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0),
                $current->getTrace(),
            ),
        ];
    }
}

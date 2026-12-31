<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Observability;

use Closure;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

/**
 * Tells the bound {@see ErrorReporterInterface} each unexpected error, once: the one
 * of a request that was answered with 500 or more, after the answer went out; the one
 * of a command; and the one of a queued work that is not tried again.
 *
 * What looks like a secret is hidden first. The reporter gets one entry of context,
 * `error`, with `code` and `requestId`, `version` and `environment`, the same of the
 * line of the log. A reporter that throws costs one line in the log.
 *
 * The container builds it: {@see KernelPasses} registers it for every host. A host
 * calls {@see self::warnWithoutDestination()} when it compiles its container.
 *
 * @api
 */
final class ErrorReports implements EventSubscriberInterface
{
    /** The `code` of a command that ended with an error. */
    public const string COMMAND_FAILED = 'command_failed';

    /** The `code` of a work that is not tried again. */
    public const string WORK_FAILED = 'work_failed';

    /** The `code` of a request, the one of the answer. */
    public const string SERVER_ERROR = 'server_error';

    /** What of the line of the log goes to another company: no id of a person. */
    private const array FIELDS = ['requestId', 'version', 'environment'];

    /** The exit code of a command that was called in a wrong way: nothing failed. */
    private const int WRONG_CALL = 2;

    private ?Throwable $ofRequest = null;

    /** @var array<string, mixed> */
    private array $trace = [];

    private bool $warned = false;

    /**
     * @param Closure(): ErrorReporterInterface $reporter asked at the first error: a request with none does not build it
     */
    public function __construct(
        private readonly Closure $reporter,
        private readonly LogTrace $logTrace,
        private readonly ThrowableTextRedactor $redactor,
        private readonly LoggerInterface $logger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['forget', 4096],
            // Right after the unwrap (64): a listener that answers stops the others.
            KernelEvents::EXCEPTION => ['keep', 63],
            KernelEvents::TERMINATE => ['ofRequest', 0],
            // The names of `ConsoleEvents`, whose package is optional. The last one,
            // when the exit code is known.
            'console.error' => ['ofCommand', -1024],
            // After the retry and the failure transport, and before who acted is forgotten.
            WorkerMessageFailedEvent::class => ['ofWork', -1024],
        ];
    }

    public function forget(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->ofRequest = null;
        }
    }

    public function keep(ExceptionEvent $event): void
    {
        $this->ofRequest = $event->getThrowable();
        $this->trace = $this->trace();
    }

    public function ofRequest(TerminateEvent $event): void
    {
        $error = $this->ofRequest;
        $this->ofRequest = null;

        if ($error instanceof Throwable && $event->getResponse()->getStatusCode() >= 500) {
            $this->report($error, self::SERVER_ERROR, $this->trace);
        }
    }

    public function ofCommand(ConsoleErrorEvent $event): void
    {
        if (!$event->getError() instanceof ConsoleException && self::WRONG_CALL !== $event->getExitCode()) {
            $this->report(self::cause($event->getError()), self::COMMAND_FAILED, $this->trace());
        }
    }

    public function ofWork(WorkerMessageFailedEvent $event): void
    {
        if (!$event->willRetry()) {
            $this->ofWorkWithNoWorker($event->getThrowable());
        }
    }

    /**
     * The one of a work that no worker runs, such as a recurring command in the tick
     * of a host. Who runs it calls this, since no event says that it failed.
     */
    public function ofWorkWithNoWorker(Throwable $error): void
    {
        $this->report(self::cause($error), self::WORK_FAILED, $this->trace());
    }

    /**
     * Says, once, that the tool is on and that nothing gets to it. Called at the start.
     */
    public function warnWithoutDestination(): void
    {
        if ($this->warned) {
            return;
        }

        $this->warned = true;

        try {
            $reporter = ($this->reporter)();
        } catch (Throwable $throwable) {
            $this->failed($throwable);

            return;
        }

        if ($reporter instanceof SentryErrorReporter && !$reporter->hasDestination()) {
            $this->logger->warning('[boot] The error reports go nowhere: SentryErrorReporter is bound, and Sentry has no DSN. Call Sentry\init() with one before the application starts, or set SENTRY_DSN.');
        }
    }

    /**
     * The wrapper of the bus has the same class for every failure, and a tool groups by class.
     */
    private static function cause(Throwable $error): Throwable
    {
        return $error instanceof HandlerFailedException ? $error->getPrevious() ?? $error : $error;
    }

    /**
     * @param array<string, mixed> $trace
     */
    private function report(Throwable $error, string $code, array $trace): void
    {
        try {
            ($this->reporter)()->report($this->redactor->redact($error), ['error' => ['code' => $code] + $trace]);
        } catch (Throwable $throwable) {
            $this->failed($throwable);
        }
    }

    private function failed(Throwable $throwable): void
    {
        $this->logger->warning('An error was not reported to the tool, because the reporter failed: {error}', ['error' => $throwable->getMessage(), 'exception' => $throwable]);
    }

    /**
     * @return array<string, mixed>
     */
    private function trace(): array
    {
        return array_filter(array_intersect_key($this->logTrace->of(''), array_flip(self::FIELDS)), static fn (mixed $value): bool => $value !== null);
    }
}

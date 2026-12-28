<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Formatter\MiddagLineFormatter;
use Middag\Framework\Logging\Handler\DebugSwitchHandler;
use Middag\Framework\Logging\Handler\RotatingStreamHandler;
use Middag\Framework\Logging\Processor\ActorOriginProcessor;
use Middag\Framework\Logging\Processor\RedactionProcessor;
use Middag\Framework\Logging\Processor\TraceProcessor;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * PSR-3 logger factory. Produces one cached `LoggerInterface` per
 * `(module, channel)` tuple backed by Monolog with a hour-bucket file
 * handler (`RotatingStreamHandler`), the legacy line format
 * (`MiddagLineFormatter`), and an actor/origin processor.
 *
 * When the factory is disabled (`$enabled = false`) callers receive a
 * `NullLogger` so production code paths can stay unchanged.
 *
 * Every produced logger redacts sensitive context keys, and the secrets in the
 * text of the message and of the fields, before write via a
 * {@see RedactionProcessor}; bind a custom {@see SecretRedactorInterface} (4th
 * constructor argument) to extend or replace the default key list.
 *
 * With a {@see LogTrace}, each line ends with the id of the request, the version,
 * the environment and the name of the event; its beginning does not change.
 *
 * With a {@see DebugSwitch}, a channel writes its `debug` lines only while the
 * detailed log of its module is on. Without one, it writes them always.
 *
 * @api
 */
final class LoggerFactory
{
    /** @var array<string, LoggerInterface> */
    private array $cache = [];

    private readonly SecretRedactorInterface $redactor;

    public function __construct(
        private readonly string $basePath,
        private readonly ActorResolverInterface $actor,
        private readonly OriginResolverInterface $origin,
        private readonly bool $enabled = true,
        ?SecretRedactorInterface $redactor = null,
        private readonly ?LogTrace $trace = null,
        private readonly ?DebugSwitch $debug = null,
    ) {
        $this->redactor = $redactor ?? new DefaultSecretRedactor();
    }

    /**
     * Resolves the PSR-3 logger for a `(module, channel)` tuple, defaulting
     * to `('core', 'system')`. The tuple drives the on-disk path
     * (`{basePath}/{module}/{channel}/...` via `RotatingStreamHandler`), so
     * the same tuple always yields the identical cached instance. When the
     * factory is disabled a `NullLogger` is returned (and cached) instead.
     *
     * `forChannel()` is a non-static instance method, so wire it as a DI factory
     * on the constructed service instance, not the class string, e.g.
     * `->setFactory([new Reference('Middag\Framework\Logging\LoggerFactory'), 'forChannel'])`.
     */
    public function forChannel(string $module = 'core', string $channel = 'system'): LoggerInterface
    {
        $key = $module . '|' . $channel;

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        if (!$this->enabled) {
            return $this->cache[$key] = new NullLogger();
        }

        $handler = new RotatingStreamHandler($this->basePath, $module, $channel);
        $handler->setFormatter(new MiddagLineFormatter());

        $logger = new Logger($module . '/' . $channel);
        // The logger stays Monolog's, for who reads its name or adds a handler.
        $logger->setExceptionHandler(static fn (Throwable $failure, LogRecord $record) => FailSafeLogger::tellOfLostLine($record->level->toPsrLogLevel(), $failure));
        $logger->pushProcessor(new RedactionProcessor($this->redactor));
        $logger->pushProcessor(new ActorOriginProcessor($this->actor, $this->origin));

        if ($this->trace instanceof LogTrace) {
            $logger->pushProcessor(new TraceProcessor($this->trace));
        }

        $logger->pushHandler($this->debug instanceof DebugSwitch ? new DebugSwitchHandler($handler, $this->debug, $module) : $handler);

        return $this->cache[$key] = $logger;
    }

    /**
     * @internal for the command that turns on the detailed log, which says when nobody writes it
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @internal convenience for disabled-logging wiring; not part of the public factory contract
     */
    public function nullLogger(): LoggerInterface
    {
        return new NullLogger();
    }

    /**
     * @internal convenience for disabled-logging wiring; not part of the public factory contract
     */
    public function disabledHandler(): NullHandler
    {
        return new NullHandler();
    }
}

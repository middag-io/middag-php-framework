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

use InvalidArgumentException;

/**
 * What one {@see WorkerFactory::run()} call is allowed to do.
 *
 * @api
 */
final readonly class WorkerRunOptions
{
    /**
     * @param null|int  $messageLimit      stop after this many handled messages
     * @param null|int  $memoryLimit       stop above this many bytes of memory
     * @param null|int  $timeLimit         stop after this many seconds (`Worker::run()` option `time_limit`)
     * @param null|int  $failureLimit      stop after this many failed messages
     * @param bool      $stopWhenIdle      stop as soon as a round finds nothing to handle
     * @param int       $sleepMicroseconds sleep between idle rounds
     * @param list<int> $signals           signals (`SIGTERM`, `SIGINT`) that stop the run; empty installs no handler
     */
    public function __construct(
        public ?int $messageLimit = null,
        public ?int $memoryLimit = null,
        public ?int $timeLimit = null,
        public ?int $failureLimit = null,
        public bool $stopWhenIdle = false,
        public int $sleepMicroseconds = 1_000_000,
        public array $signals = [],
    ) {
        foreach (['messageLimit' => $messageLimit, 'memoryLimit' => $memoryLimit, 'timeLimit' => $timeLimit, 'failureLimit' => $failureLimit] as $name => $value) {
            if ($value !== null && $value < 1) {
                throw new InvalidArgumentException(sprintf('WorkerRunOptions::$%s must be a positive integer or null, %d given.', $name, $value));
            }
        }

        if ($sleepMicroseconds < 0) {
            throw new InvalidArgumentException('WorkerRunOptions::$sleepMicroseconds must not be negative.');
        }

        foreach ($signals as $signal) {
            if ($signal < 1) {
                throw new InvalidArgumentException('WorkerRunOptions::$signals must be a list of signal numbers.');
            }
        }
    }

    /**
     * The options `Worker::run()` itself takes.
     *
     * @return array{sleep: int, time_limit: ?int}
     */
    public function toRunOptions(): array
    {
        return ['sleep' => $this->sleepMicroseconds, 'time_limit' => $this->timeLimit];
    }
}

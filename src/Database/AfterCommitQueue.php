<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database;

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The work that waits for a commit, for who implements
 * {@see TransactionManagerInterface::afterCommit()}.
 *
 * One object serves one connection. Whatever opens a transaction on that
 * connection calls `open()` after it opened a boundary, and `commit()` or
 * `rollback()` after that boundary really ended. The queue touches no database.
 *
 * - `commit()` of an inner boundary hands its work to the outer one. The
 *   outermost one runs the list, in the order of registration.
 * - `rollback()` drops the work of its boundary, and nothing else.
 * - Work registered while a list runs goes to the end of that list, and so does
 *   the list of a transaction that a work opened, after its commit.
 * - A work that fails is told to the log. Nothing is thrown, and the others run.
 *
 * @api
 */
final class AfterCommitQueue
{
    /** @var list<list<callable(): void>> the work of each open boundary, the outermost first */
    private array $boundaries = [];

    /** @var null|list<callable(): void> the list that runs now */
    private ?array $running = null;

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * A boundary was opened.
     */
    public function open(): void
    {
        $this->boundaries[] = [];
    }

    /**
     * Whether a boundary is open.
     */
    public function isOpen(): bool
    {
        return $this->boundaries !== [];
    }

    /**
     * Keep the work for the commit; with no boundary open, run it now.
     *
     * @param callable(): void $work
     */
    public function add(callable $work): void
    {
        $innermost = array_key_last($this->boundaries);

        if ($innermost !== null) {
            $this->boundaries[$innermost][] = $work;

            return;
        }

        $this->run([$work]);
    }

    /**
     * The innermost boundary was committed.
     */
    public function commit(): void
    {
        $work = array_pop($this->boundaries) ?? [];
        $outer = array_key_last($this->boundaries);

        if ($outer !== null) {
            $this->boundaries[$outer] = [...$this->boundaries[$outer], ...$work];

            return;
        }

        $this->run($work);
    }

    /**
     * The innermost boundary was undone.
     */
    public function rollback(): void
    {
        array_pop($this->boundaries);
    }

    /**
     * Say in the log that a work does not run, because the transaction it was
     * asked in is not one whose end the caller can see.
     */
    public function refuse(string $reason): void
    {
        $this->logger->error('A work asked for after the commit does not run: ' . $reason);
    }

    /** @param list<callable(): void> $work */
    private function run(array $work): void
    {
        if ($this->running !== null) {
            $this->running = [...$this->running, ...$work];

            return;
        }

        $this->running = $work;

        try {
            while ($this->running !== []) {
                $next = array_shift($this->running);

                try {
                    $next();
                } catch (Throwable $throwable) {
                    $this->logger->error('A work that ran after the commit failed. What was committed stays.', ['exception' => $throwable]);
                }
            }
        } finally {
            $this->running = null;
        }
    }
}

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
 * It also knows whether the code that runs now is inside a call of the library that
 * opens a transaction ({@see self::during()}). The two are not the same: in a
 * transaction that somebody else opened, the call is inside one, and no boundary
 * is open here, because its end is not seen.
 *
 * @api
 */
final class AfterCommitQueue
{
    /** @var list<array{first: list<callable(): void>, then: list<callable(): void>}> the work of each open boundary, the outermost first */
    private array $boundaries = [];

    /** @var null|list<callable(): void> the list that runs now */
    private ?array $running = null;

    /** How many calls of the library are running their work. */
    private int $depth = 0;

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * A boundary was opened.
     */
    public function open(): void
    {
        $this->boundaries[] = ['first' => [], 'then' => []];
    }

    /**
     * Whether a boundary is open.
     */
    public function isOpen(): bool
    {
        return $this->boundaries !== [];
    }

    /**
     * Run the work of a call that opens a transaction, or joins one that is open,
     * whoever opened it. While it runs, nothing leaves ({@see self::isInside()}).
     *
     * @template T
     *
     * @param callable(mixed...): T $work
     *
     * @return T
     */
    public function during(callable $work, mixed ...$arguments): mixed
    {
        ++$this->depth;

        try {
            return $work(...$arguments);
        } finally {
            --$this->depth;
        }
    }

    /**
     * Whether the code that runs now is inside a transaction of the library: in
     * the work of a call, or before the commit of a boundary.
     */
    public function isInside(): bool
    {
        return $this->depth > 0 || $this->isOpen();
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
            $this->boundaries[$innermost]['then'][] = $work;

            return;
        }

        $this->run([], [$work]);
    }

    /**
     * Keep the work for the commit, before every one given to {@see self::add()}.
     * It is for what the others count on, such as a cache that lets go of the
     * value of before.
     *
     * @param callable(): void $work
     *
     * @internal
     */
    public function addFirst(callable $work): void
    {
        $innermost = array_key_last($this->boundaries);

        if ($innermost !== null) {
            $this->boundaries[$innermost]['first'][] = $work;

            return;
        }

        $this->run([$work], []);
    }

    /**
     * The innermost boundary was committed.
     */
    public function commit(): void
    {
        $work = array_pop($this->boundaries) ?? ['first' => [], 'then' => []];
        $outer = array_key_last($this->boundaries);

        if ($outer !== null) {
            $this->boundaries[$outer] = [
                'first' => [...$this->boundaries[$outer]['first'], ...$work['first']],
                'then' => [...$this->boundaries[$outer]['then'], ...$work['then']],
            ];

            return;
        }

        $this->run($work['first'], $work['then']);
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

    /**
     * @param list<callable(): void> $first
     * @param list<callable(): void> $then
     */
    private function run(array $first, array $then): void
    {
        if ($this->running !== null) {
            $this->running = [...$first, ...$this->running, ...$then];

            return;
        }

        $this->running = [...$first, ...$then];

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

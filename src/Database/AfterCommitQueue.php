<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database;

use Closure;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The work that waits for a commit, for who implements
 * {@see TransactionManagerInterface::afterCommit()}.
 *
 * One object serves one connection. Whatever opens a transaction on that
 * connection calls `open()` after it opened a boundary, and `commit()` or
 * `rollback()` after that boundary really ended, or `endUnknown()` when nobody
 * knows how it ended. The queue touches no database.
 *
 * - `commit()` of an inner boundary hands its work to the outer one. The
 *   outermost one runs the list, in the order of registration.
 * - `rollback()` drops the work of its boundary, and nothing else.
 * - `endUnknown()` drops it too, and the cache is still cleared.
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
    /** @var list<array{first: array<array-key, callable(): void>, then: list<callable(): void>, always: array<array-key, callable(): void>}> the work of each open boundary, the outermost first */
    private array $boundaries = [];

    /** @var null|array<array-key, callable(): void> the list that runs now */
    private ?array $running = null;

    /** How many calls of the library are running their work. */
    private int $depth = 0;

    /** @var null|Closure(callable(): void, string): void */
    private ?Closure $whenCleared = null;

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * A boundary was opened.
     */
    public function open(): void
    {
        $this->boundaries[] = ['first' => [], 'then' => [], 'always' => []];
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
     * @param string           $name what it does, never a number: two with the same name do the same, and one of them runs
     *
     * @internal
     */
    public function addFirst(callable $work, string $name = ''): void
    {
        $innermost = array_key_last($this->boundaries);

        if ($innermost !== null) {
            if ($name === '') {
                $this->boundaries[$innermost]['first'][] = $work;
            } else {
                $this->boundaries[$innermost]['first'][$name] = $work;
            }

            return;
        }

        $this->run([$work], []);
    }

    /**
     * What was given to {@see self::addFirst()} in the innermost boundary, and did not
     * run yet, by its name.
     *
     * It is for a host whose boundary is inside a transaction of other code: the end
     * of the boundary runs it before that code commits, so the host runs it once more
     * after that. Ask before the end.
     *
     * @return array<array-key, callable(): void>
     *
     * @internal
     */
    public function clearings(): array
    {
        $innermost = array_key_last($this->boundaries);

        return $innermost === null ? [] : [...$this->boundaries[$innermost]['always'], ...$this->boundaries[$innermost]['first']];
    }

    /**
     * Tell the host of each clearing that ran at once, because no boundary was open.
     * A transaction of other code may be, and the host alone can ask: then it runs the
     * clearing once more after that one.
     *
     * @param Closure(callable(): void, string): void $told receives what clears again, and its name
     *
     * @internal
     */
    public function whenCleared(Closure $told): void
    {
        $this->whenCleared = $told;
    }

    /**
     * @param callable(): void $work
     *
     * @internal called by the cache
     */
    public function cleared(callable $work, string $name): void
    {
        if ($this->whenCleared instanceof Closure) {
            ($this->whenCleared)($work, $name);
        }
    }

    /**
     * The innermost boundary was committed.
     */
    public function commit(): void
    {
        $work = array_pop($this->boundaries);

        if ($work !== null) {
            $this->leave($work['first'], $work['then'], $work['always']);
        }
    }

    /**
     * The innermost boundary was undone.
     */
    public function rollback(): void
    {
        $work = array_pop($this->boundaries);

        if ($work !== null) {
            $this->leave([], [], $work['always']);
        }
    }

    /**
     * The innermost boundary ended, and nobody knows whether it was saved: the
     * server ended the transaction by itself, or the commit had no answer. A commit
     * that the database refused is a `rollback()`.
     *
     * The work of the boundary never runs, and the log says so. The cache is still
     * cleared, because the value of before may be the wrong one now: after the
     * outermost boundary ends, also when that one is undone. With no boundary open
     * nothing happens.
     *
     * It says nothing of the boundaries around: whoever knows that they ended too
     * calls it for each one.
     */
    public function endUnknown(): void
    {
        $work = array_pop($this->boundaries);

        if ($work === null) {
            return;
        }

        if ($work['then'] !== []) {
            $this->refuse('nobody knows whether the transaction was saved.');
        }

        $this->leave([], [], [...$work['always'], ...$work['first']]);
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
     * Hands to the boundary around what is left of the one that ended, or runs it
     * when that was the outermost.
     *
     * @param array<array-key, callable(): void> $first
     * @param list<callable(): void>             $then
     * @param array<array-key, callable(): void> $always
     */
    private function leave(array $first, array $then, array $always): void
    {
        $outer = array_key_last($this->boundaries);

        if ($outer === null) {
            $this->run([...$always, ...$first], $then);

            return;
        }

        $around = $this->boundaries[$outer];
        $this->boundaries[$outer] = [
            'first' => [...$around['first'], ...$first],
            'then' => [...$around['then'], ...$then],
            'always' => [...$around['always'], ...$always],
        ];
    }

    /**
     * @param array<array-key, callable(): void> $first
     * @param list<callable(): void>             $then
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

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\Symfony;
use Middag\Framework\Tests\Cases\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class QueueCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    private mixed $exceptionHandler;

    private mixed $errorHandler;

    protected function setUp(): void
    {
        $this->exceptionHandler = get_exception_handler();
        $this->errorHandler = get_error_handler();
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        // A worker that died never puts back the handlers that its console set.
        while (get_exception_handler() !== $this->exceptionHandler && get_exception_handler() !== null) {
            restore_exception_handler();
        }

        while (get_error_handler() !== $this->errorHandler && get_error_handler() !== null) {
            restore_error_handler();
        }

        $this->project->remove();
    }

    /** Asking to come back later moves the work, and not its end. */
    #[Test]
    public function workThatComesBackAfterItsTotalTimeEnds(): void
    {
        $suite = CaseSet::named('queue')->suite;
        $deadline = $suite['type_defaults']['deadline'];
        $queue = new QueueAdapter($suite, $this->project->directory);
        $queue->enqueue(['at' => 0, 'id' => 'j1', 'type' => 'plain']);
        $queue->claim(['at' => 0, 'id' => 'j1']);
        $queue->finish(['at' => 5, 'id' => 'j1', 'attempt' => 1, 'result' => 'later', 'seconds' => $deadline, 'code' => 'not_ready']);
        self::assertSame(['skip' => 'deadline'], $queue->claim(['at' => $deadline + 5, 'id' => 'j1']));
        $end = $queue->get(['at' => $deadline + 5, 'id' => 'j1']);
        self::assertSame(['ended', 'failed', 'deadline'], [$end['status'], $end['outcome'], $end['code']]);
    }

    protected static function set(): string
    {
        return 'queue';
    }

    protected static function known(): array
    {
        $known = [
            'q49' => new Known(Outcome::Fails, 'By decision, a type is named once in the log of each process. The worker that finds the lost work is another process than the one of the failure, so it names the type again. It says that the work may have run, as the case asks.', [5 => ['warned']]),
            'q50' => new Known(Outcome::Fails, 'When the attempt that is lost is the last one, the log says that the worker did not finish, and not that the effect may have happened. The work is kept, with that reason.', [9 => ['may_have_happened']]),
        ];

        if (!Symfony::isAtLeast('8.1')) {
            $known['q51'] = new Known(Outcome::Fails, 'Only with symfony/doctrine-messenger 7.4: a row that cannot be read is taken out and ends the worker, and is not kept with what failed. Nothing is built.', [2 => ['failed'], 3 => ['failed']]);
        }

        return $known;
    }

    protected function adapter(array $suite, array $case, string $path): QueueAdapter
    {
        return new QueueAdapter($suite, $this->project->directory);
    }
}

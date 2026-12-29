<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule;

use Fiber;
use LogicException;
use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\ScheduleOptions;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\Schedule\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Schedule\App\src\Runs;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\LockFactory;

/**
 * Runs the schedules of a standalone application with `messenger:consume`, and
 * by hand with `middag:recurring:run`. Each schedule has its worker, so what a
 * case turns on is what is consumed.
 *
 * A process that looks and starts something stops in the middle of the work, in
 * a fiber, until the case ends it. The next look is of another process, over the
 * same locks and the same state.
 */
final class ScheduleAdapter
{
    private readonly Notices $notices;

    private readonly Locks $locks;

    private readonly ArrayAdapter $state;

    private ?RunningApplication $idle = null;

    /** @var list<string> */
    private array $only = [];

    /** @var array<string, array<int, array{Fiber<mixed, mixed, mixed, int>, RunningApplication}>> the runs that did not end, by their number */
    private array $running = [];

    /** @var array<string, int> */
    private array $count = [];

    public function __construct(private readonly string $folder)
    {
        $this->notices = new Notices();
        $this->locks = new Locks();
        $this->state = new ArrayAdapter();
        [Runs::$begun, Runs::$due] = [[], []];
    }

    /**
     * The first look of a process, which begins to count from there.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        $this->only = $step['only'];
        $this->tick($step);

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function tick(array $step): array
    {
        $this->at($step);
        [Runs::$begun, Runs::$due] = [[], []];
        $process = $this->idle ?? $this->application();
        $this->idle = null;
        $run = $this->begin($process, ['command' => 'messenger:consume', 'receivers' => array_map(static fn (string $name): string => "scheduler_{$name}", $this->only), '--stop-when-empty' => true, '--keepalive' => 0]);

        return [
            'started' => Runs::$begun,
            'due' => Runs::$due,
            'runs' => $run === null ? [] : [$run],
            'skipped' => $this->notices->skipped(),
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function end(array $step): array
    {
        $this->at($step);
        $number = $step['run'] ?? array_key_last($this->running[$step['name']] ?? []) ?? throw new LogicException('Nothing runs.');
        [$fiber, $process] = $this->running[$step['name']][$number];
        unset($this->running[$step['name']][$number]);
        $turns = $this->locks->turns();
        $fiber->resume();

        if (!$fiber->isTerminated()) {
            throw new LogicException('Another run began right after this one.');
        }

        $this->idle = $process;

        return ['ended' => $this->locks->turns() < $turns];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function run(array $step): array
    {
        $this->at($step);
        $code = null;
        $run = $this->begin($this->application(), ['command' => RunRecurringCommand::NAME, RunRecurringCommand::ARGUMENT => str_replace('_', '', ucwords($step['name'], '_')), '--' . RunRecurringCommand::BY => $step['by']], $code);

        return ['started' => $run !== null, 'by' => $this->notices->askedBy(), 'code' => $code === RunRecurringCommand::ALREADY_RUNNING ? 'already_running' : $code];
    }

    /** @param array<string, mixed> $step */
    private function at(array $step): void
    {
        CaseClock::$now = (int) strtotime($step['at']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return null|int the number of the run that began
     */
    private function begin(RunningApplication $process, array $arguments, ?int &$code = null): ?int
    {
        $fiber = new Fiber(static function () use ($process, $arguments): int {
            $console = $process->console();
            $console->setAutoExit(false);
            $console->setCatchExceptions(false);
            $output = new BufferedOutput();
            $code = $console->run(new ArrayInput($arguments + ['--no-interaction' => true]), $output);

            return $code === Command::SUCCESS || $code === RunRecurringCommand::ALREADY_RUNNING ? $code : throw new LogicException($output->fetch());
        });
        $fiber->start();

        if ($fiber->isTerminated()) {
            $this->idle ??= $process;
            $code = $fiber->getReturn();

            return null;
        }

        $name = Runs::$begun[array_key_last(Runs::$begun)];
        $number = $this->count[$name] = ($this->count[$name] ?? 0) + 1;
        $this->running[$name][$number] = [$fiber, $process];

        return $number;
    }

    private function application(): RunningApplication
    {
        return Applications::start(
            projectDir: $this->folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->notices,
            rateLimit: null,
            schedule: new ScheduleOptions(new LockFactory($this->locks), $this->state),
        );
    }
}

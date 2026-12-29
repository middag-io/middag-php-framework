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

use Doctrine\DBAL\Connection;
use Fiber;
use LogicException;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Worker\DeliveryDeadlineException;
use Middag\Framework\Bus\Worker\HeldDeliveryException;
use Middag\Framework\Bus\Worker\LostDeliveryException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\Queue\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Queue\App\src\NotACommand;
use Middag\Framework\Tests\Cases\Queue\App\src\Services;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\Symfony;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

require_once __DIR__ . '/transport-clock.php';

/**
 * Runs the steps on the queue of a standalone application: `doctrine://`, the
 * bus that a service receives, and `messenger:consume`.
 *
 * Each worker is another application over the same database, and stops in the
 * middle of the work, in a fiber, until the case says how it ends. The table is
 * the queue: nothing is announced, and there is no record of a job that ended
 * well. What a step asks about a job is read in the row.
 */
final class QueueAdapter
{
    private const array TYPES = ['plain', 'receipt'];

    private readonly Warnings $warnings;

    private readonly DatabaseServer $server;

    private readonly Connection $dbal;

    private readonly MessageBusInterface $bus;

    private readonly ConnectionAdapterInterface $connection;

    /** The worker that stays, and that finds what the others left. */
    private readonly RunningApplication $survivor;

    /** @var array<string, list<Fiber<mixed, mixed, mixed, mixed>>> the workers that took each job, in order */
    private array $workers = [];

    /** @var array<string, array{type: string, at: int}> */
    private array $sent = [];

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder)
    {
        CaseClock::$now = CaseClock::START;
        NotACommand::$built = 0;
        Services::$received = null;
        $this->warnings = new Warnings();
        $this->server = DatabaseServer::emptyDatabase($folder);
        $this->survivor = $this->application();
        $this->command($this->survivor, ['command' => 'services']);
        $services = Services::$received ?? throw new LogicException('The service received nothing.');
        $this->bus = $services->bus;
        $this->connection = $services->connection;
        $this->dbal = $services->dbal;
        $this->command($this->survivor, ['command' => 'messenger:setup-transports']);
    }

    public static function typeOf(string $class): string
    {
        return strtolower(substr((string) strrchr($class, '\\'), 1));
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function enqueue(array $step): array
    {
        $this->at($step);
        $class = 'Middag\Framework\Tests\Cases\Queue\App\src\\' . ucfirst($step['type']);
        $this->sent[$step['id']] = ['type' => $step['type'], 'at' => $step['at']];

        try {
            $this->connection->transaction(function () use ($class, $step): void {
                $this->bus->dispatch(new $class($step['id']));

                if ($step['undo'] ?? false) {
                    throw new Undone();
                }
            });
        } catch (Undone) {
            return ['job' => $step['id']];
        }

        return ['job' => $step['id'], 'created' => $this->row($step['id']) !== null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function claim(array $step): array
    {
        $this->at($step);
        $id = $step['id'];
        $before = $this->row($id);
        $worker = $this->consume($this->application());

        if ($worker->isSuspended()) {
            // The handler says which job reached it.
            $this->workers[$id][] = $worker;

            return ['attempt' => ($before['retries'] ?? 0) + 1];
        }

        return ['skip' => match (true) {
            $before === null, $before['failed'], $before['running'] => 'not_pending',
            $before['available_at'] > $step['at'] => 'not_due',
            $this->row($id)['error'] === DeliveryDeadlineException::class => 'deadline',
            default => null,
        }];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function finish(array $step): array
    {
        $this->at($step);
        $before = $this->row($step['id']);
        $worker = $this->workers[$step['id']][$step['attempt'] - 1] ?? throw new LogicException('No worker took it.');
        $worker->resume($step);
        $after = $this->row($step['id'], $step['code'] ?? null);
        $warnings = $this->warnings->read();

        if ($before === $after && $before !== null) {
            // The library says nothing to the late worker. What the case asks is that it changes nothing.
            return ['error' => 'job_claim_lost'];
        }

        if ($after === null || $after['failed']) {
            return ['status' => $step['result'] === 'hold' && $after !== null ? 'held' : 'ended'] + $warnings;
        }

        return ['status' => 'pending', 'available_at' => $after['available_at']] + $warnings;
    }

    /**
     * The worker that stays runs once for each job that lost its worker, or whose
     * total time is over. That is when the library notices them.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function recover(array $step): array
    {
        $this->at($step);
        $lost = [];

        foreach ($this->sent as $id => $sent) {
            $row = $this->row($id);

            if ($row === null || $row['failed'] || $row['running']) {
                continue;
            }

            $deadline = $sent['at'] + $this->type($sent['type'])['deadline'];

            if (!$row['taken'] && $step['at'] < $deadline) {
                continue;
            }

            if ($this->consume($this->survivor)->isSuspended()) {
                throw new LogicException("The work of {$id} began again, with no notice that it was lost or late.");
            }

            if ($row['taken']) {
                $lost[] = $id;
            }
        }

        return ['lost' => $lost] + $this->warnings->read();
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        $this->at($step);
        $row = $this->row($step['id']);

        if ($row === null) {
            return ['missing' => true];
        }

        if (!$row['failed']) {
            return [
                'status' => $row['running'] ? 'running' : 'pending',
                'outcome' => null,
                'attempts' => $row['retries'] + (int) $row['running'],
                'failures' => $row['retries'],
                'code' => $row['error'] === LostDeliveryException::class ? 'worker_lost' : null,
            ];
        }

        // The place of what failed keeps the class of the error, and never its text.
        $begun = $row['error'] === DeliveryDeadlineException::class ? 0 : 1;

        return match ($row['error']) {
            HeldDeliveryException::class => ['status' => 'held', 'outcome' => 'unknown', 'code' => 'worker_lost'],
            LostDeliveryException::class => ['status' => 'ended', 'outcome' => 'unknown', 'code' => 'worker_lost'],
            DeliveryDeadlineException::class => ['status' => 'ended', 'outcome' => 'failed', 'code' => 'deadline'],
            UnrecoverableMessageHandlingException::class => ['status' => 'ended', 'outcome' => 'refused'],
            default => ['status' => 'ended', 'outcome' => 'failed'],
        } + ['attempts' => $row['retries'] + $begun, 'failures' => $row['retries'] + $begun];
    }

    /**
     * Somebody writes in the table. `shell` is a name that is no class, and
     * `constructor` a class that does something when it is built.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function arrive(array $step): array
    {
        $type = match ($step['type']) {
            'constructor' => NotACommand::class,
            'shell' => 'shell',
            default => 'Middag\Framework\Tests\Cases\Queue\App\src\\' . ucfirst($step['type']),
        };
        $now = gmdate('Y-m-d H:i:s', CaseClock::$now);
        $this->insert(['body' => '{"id":"' . $step['type'] . '"}', 'headers' => json_encode(['type' => $type], JSON_THROW_ON_ERROR), 'queue_name' => 'receipt', 'created_at' => $now, 'available_at' => $now]);

        try {
            $worker = $this->consume($this->application());
        } catch (MessageDecodingFailedException) {
            // On Symfony 7.4 what cannot be read is taken out, and ends the worker.
            return ['built' => NotACommand::$built > 0, 'failed' => $this->row($step['type'])['failed'] ?? false];
        }
        $built = $worker->isSuspended() || NotACommand::$built > 0;

        if ($worker->isSuspended()) {
            $worker->resume(['result' => 'done']);
        }

        return ['built' => $built, 'failed' => $this->row($step['type'])['failed'] ?? false];
    }

    /** @param array<string, string> $row in the time of the case, so it does not pass by {@see TransportTime} */
    private function insert(array $row): void
    {
        $this->dbal->executeStatement(sprintf('INSERT INTO messenger_messages (%s) VALUES (%s)', implode(', ', array_keys($row)), implode(', ', array_map($this->dbal->quote(...), $row))));
    }

    /** @return array<string, mixed> */
    private function type(string $name): array
    {
        return ($this->suite['types'][$name] ?? []) + $this->suite['type_defaults'];
    }

    /** @param array<string, mixed> $step */
    private function at(array $step): void
    {
        CaseClock::$now = CaseClock::START + $step['at'];
        if (!Symfony::isAtLeast('8.2')) {
            TransportTime::awaitTheStartOfASecond();
        }
    }

    /** What each type declares, in the options of the library. The total time and what to do with lost work are in its class. */
    private function application(): RunningApplication
    {
        $transports = ['failed' => new TransportOptions('doctrine://default?queue_name=failed')];

        foreach (self::TYPES as $name) {
            $type = $this->type($name);
            $waits = $type['retry'];
            // The transport offers a message again after this time, and not at it.
            $timeout = $type['timeout'] + $this->suite['lease_margin'] - 1;
            $transports[$name] = new TransportOptions(
                "doctrine://default?queue_name={$name}&redeliver_timeout={$timeout}",
                // The type that declares nothing takes the waits of the library. No random part: the case says the second.
                retryStrategy: $name === 'plain'
                    ? ['jitter' => 0.0]
                    : ['max_retries' => $type['max_failures'] - 1, 'delay' => $waits[0] * 1000, 'multiplier' => ($waits[1] ?? $waits[0]) / $waits[0], 'jitter' => 0.0],
            );
        }

        return Applications::start(
            projectDir: $this->folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->warnings,
            transports: $transports,
            failureTransport: 'failed',
            databaseUrl: $this->server->url,
            rateLimit: null,
        );
    }

    /** @return Fiber<mixed, mixed, mixed, mixed> suspended when the work began */
    private function consume(RunningApplication $application): Fiber
    {
        // No renewal: the case has a clock of its own, and the renewal comes from a signal of the system.
        return $this->inFiber($application, ['command' => 'messenger:consume', 'receivers' => self::TYPES, '--limit' => 1, '--stop-when-empty' => true, '--keepalive' => 0]);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return Fiber<mixed, mixed, mixed, mixed>
     */
    private function inFiber(RunningApplication $application, array $arguments): Fiber
    {
        $fiber = new Fiber(fn () => $this->command($application, $arguments));
        $fiber->start();

        return $fiber;
    }

    /** @param array<string, mixed> $arguments */
    private function command(RunningApplication $application, array $arguments): void
    {
        $console = $application->console();
        $console->setAutoExit(false);
        $console->setCatchExceptions(false);
        $output = new BufferedOutput();

        if ($console->run(new ArrayInput($arguments + ['--no-interaction' => true]), $output) !== 0) {
            throw new LogicException($output->fetch());
        }
    }

    /**
     * The row of a job, or null. The text of an error is never in it.
     *
     * @return null|array{id: int, failed: bool, taken: bool, running: bool, available_at: int, retries: int, error: null|string}
     */
    private function row(string $id, ?string $textOfTheError = null): ?array
    {
        foreach ($this->dbal->fetchAllAssociative('SELECT * FROM messenger_messages ORDER BY id DESC') as $row) {
            if ((json_decode((string) $row['body'], true)['id'] ?? null) !== $id) {
                continue;
            }

            if ($textOfTheError !== null && str_contains($row['headers'] . $row['body'], $textOfTheError)) {
                throw new LogicException('The text of the error is kept in the row.');
            }

            $headers = json_decode((string) $row['headers'], true);
            $retries = json_decode($headers['X-Message-Stamp-redelivery'] ?? '[]', true);
            $errors = json_decode($headers['X-Message-Stamp-error-details'] ?? '[]', true);
            $second = static fn (string $time): int => (int) strtotime($time . ' UTC') - CaseClock::START;
            $failed = $row['queue_name'] === 'failed';
            $taken = $row['delivered_at'] !== null;
            $type = $this->type($this->sent[$id]['type'] ?? 'receipt');

            return [
                'id' => (int) $row['id'],
                'failed' => $failed,
                'taken' => $taken,
                'running' => $taken && $second($row['delivered_at']) + $type['timeout'] + $this->suite['lease_margin'] > CaseClock::$now - CaseClock::START,
                'available_at' => $second($row['available_at']),
                // The move to the place of what failed adds a stamp with 0.
                'retries' => max([0, ...array_column($retries, 'retryCount')]),
                'error' => end($errors)['exceptionClass'] ?? null,
            ];
        }

        return null;
    }
}

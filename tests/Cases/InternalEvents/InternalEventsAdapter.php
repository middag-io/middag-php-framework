<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents;

use LogicException;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\InternalEvents\App\src\Happened;
use Middag\Framework\Tests\Cases\InternalEvents\App\src\Later;
use Middag\Framework\Tests\Cases\InternalEvents\App\src\LaterHandler;
use Middag\Framework\Tests\Cases\InternalEvents\App\src\Services;
use Middag\Framework\Tests\Cases\RunningApplication;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

/**
 * One operation writes a row and publishes the fact, in one transaction, with
 * the dispatcher, the transactions and the hooks that a service of a standalone
 * application receives.
 *
 * A listener that runs after the commit gives its work to `afterCommit()`, and
 * one in the queue sends a message: these are the two ways that the library has.
 */
final class InternalEventsAdapter extends AbstractLogger
{
    private readonly RunningApplication $application;

    private readonly Services $services;

    /** @var list<string> */
    private array $ran = [];

    /** @var list<string> */
    private array $after = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $lines = [];

    /** @var array<string, string> the filter of each hook that returns nothing: the library names its callback */
    private array $silent = [];

    public function __construct(string $folder)
    {
        LaterHandler::$done = [];
        LaterHandler::$failed = [];
        Services::$received = null;
        $this->application = Applications::start(
            projectDir: $folder,
            // Who develops is warned of a filter that returns nothing.
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this,
            transports: ['later' => new TransportOptions('doctrine://default?queue_name=later'), 'failed' => new TransportOptions('doctrine://default?queue_name=failed')],
            failureTransport: 'failed',
            databaseUrl: DatabaseServer::emptyDatabase($folder)->url,
        );
        $this->command(['command' => 'services']);
        $this->command(['command' => 'messenger:setup-transports']);
        $this->services = Services::$received ?? throw new LogicException('The service received nothing.');
        $this->services->dbal->executeStatement('CREATE TABLE saved (event VARCHAR(50) NOT NULL)');
    }

    /** @param array<string, mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = [(string) $message, $context];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function listen(array $step): array
    {
        $name = $step['name'];
        $fails = $step['fails'] ?? false;
        $work = function () use ($name, $fails): void {
            if ($fails) {
                throw new RuntimeException("{$name} failed");
            }
        };

        $this->services->events->addListener($step['event'], function (Happened $event) use ($step, $name, $fails, $work): void {
            if ($step['queue'] ?? false) {
                $this->services->bus->dispatch(new Later($name, $fails));

                return;
            }

            if ($step['after'] ?? false) {
                $this->services->transactions->afterCommit(function () use ($name, $work): void {
                    $work();
                    $this->after[] = $name;
                });

                return;
            }

            $work();
            $this->ran[] = $name;

            if (isset($step['publishes'])) {
                $this->services->events->dispatch($event, $step['publishes']);
            }
        });

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function publish(array $step): array
    {
        $this->ran = [];
        $this->lines = [];
        $before = count($this->after);

        try {
            $this->services->transactions->executeAtomic(function () use ($step): void {
                $this->services->dbal->insert('saved', ['event' => $step['event']]);
                $this->services->events->dispatch(new Happened($step['facts']), $step['event']);
            });
            $end = ['saved' => true];
        } catch (Throwable $throwable) {
            $end = ['saved' => false, 'error' => $throwable->getMessage()];
        }

        return $end + [
            'ran' => $this->ran,
            'after' => array_slice($this->after, $before),
            'lost' => $this->lost(),
            'warned' => $this->told('was not delivered: it was dispatched inside') !== [],
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function look(array $step): array
    {
        $waiting = $this->services->dbal->fetchFirstColumn("SELECT body FROM messenger_messages WHERE delivered_at IS NULL AND queue_name = 'later'");

        return [
            'saved' => (int) $this->services->dbal->fetchOne('SELECT COUNT(*) FROM saved'),
            'waiting' => array_map(static fn (string $body): string => json_decode($body, true, 512, JSON_THROW_ON_ERROR)['listener'], $waiting),
            'after' => $this->after,
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function filter_with(array $step): array
    {
        if (array_key_exists('returns', $step) && $step['returns'] === null) {
            $this->silent[$step['hook']] = $step['name'];
        }

        $filter = static fn (?int $value): mixed => array_key_exists('returns', $step) ? $step['returns'] : $value * ($step['times'] ?? 1) - ($step['minus'] ?? 0);
        isset($step['priority']) ? $this->services->hooks->addFilter($step['hook'], $filter, $step['priority']) : $this->services->hooks->addFilter($step['hook'], $filter);

        return [];
    }

    /**
     * The library leaves no filter out. It tells who develops of one that returned nothing.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function ask(array $step): array
    {
        $value = $this->services->hooks->applyFilters($step['hook'], $step['value']);

        return ['value' => $value, 'left_out' => [], 'told' => array_map(fn (array $context): string => $this->silent[$context['tag']], $this->told('returned nothing, and the value is lost'))];
    }

    /** @return list<array<string, mixed>> the context of each line with that text */
    public function told(string $text): array
    {
        return array_column(array_filter($this->lines, static fn (array $line): bool => str_contains($line[0], $text)), 1);
    }

    /** @return list<string> the work after the commit that failed, as the log tells it */
    private function lost(): array
    {
        return array_map(
            static fn (array $context): string => substr((string) $context['exception']->getMessage(), 0, -strlen(' failed')),
            $this->told('A work that ran after the commit failed'),
        );
    }

    /** @param array<string, mixed> $arguments */
    private function command(array $arguments): void
    {
        $console = $this->application->console();
        $console->setAutoExit(false);

        if ($console->run(new ArrayInput($arguments + ['--no-interaction' => true]), new NullOutput()) !== 0) {
            throw new LogicException("The command {$arguments['command']} failed.");
        }
    }
}

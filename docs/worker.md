# Running the worker

The bus is Symfony Messenger and the worker is Symfony's `Worker`. The framework adds one factory that builds it where a console command cannot run (a host tick) and one listener that stops it when idle. Decision: [FW-008](decisions/FW-008-command-bus-async-job-model.md).

## Standalone composition

Define transports and a failure transport once, then consume with Symfony's own commands. They are services tagged `console.command` (`MessengerConsoleCommands`), loaded by the console application of the standalone composition (FW-025).

```php
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;

MessengerDefinitions::register($container);
MessengerConfigurator::configure($container, new MessengerOptions(
    transports: [
        'async' => new TransportOptions('doctrine://default', retryStrategy: ['max_retries' => 3]),
        'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
    ],
    failureTransport: 'failed',
));
```

Mark a command for the transport with `#[AsMessage('async')]` (the message must implement `CommandInterface`, because `CommandSerializer` is the default serializer). A message with no route is handled inline.

```sh
bin/console messenger:consume async scheduler_default
bin/console messenger:failed:show
bin/console messenger:failed:retry
bin/console debug:scheduler
```

Recurring commands use `#[RecurringCommand]`; `scheduler_<name>` is the receiver to consume.

## From PHP: `WorkerFactory`

The container exposes `middag.worker_factory`; a `StandaloneApp` runs the worker as `messenger:consume` from its console. `run()` builds a new `Worker` per call on the shared dispatcher, adds the per-run listeners, and removes them again, also when the run throws.

```php
use Middag\Framework\Bus\Worker\WorkerRunOptions;

$factory->run(
    $factory->receivers('async'),
    new WorkerRunOptions(stopWhenIdle: true, messageLimit: 50, timeLimit: 50),
);
```

| Option | Effect |
|---|---|
| `messageLimit`, `failureLimit`, `memoryLimit` | Symfony's own limit listeners |
| `timeLimit` | The `time_limit` option of `Worker::run()` (symfony/messenger 7.4.10 and later, the floor of `composer.json`) |
| `stopWhenIdle` | `StopWorkerWhenIdleListener`: stop on the first idle round, no sleep |
| `signals` | `pcntl` handlers that call `stop()`; empty (default) installs none and a non-empty list without `pcntl` throws |

Retry and failure transport are Symfony's `SendFailedMessageForRetryListener` and `SendFailedMessageToFailureTransportListener`; the factory adds nothing to them. Every run also has Symfony's `StopWorkerOnCustomStopExceptionListener` (a handler that throws a `StopWorkerExceptionInterface` stops the worker) and `ResetMemoryUsageListener`, a new instance per run.

## Host receiver contract

A host (Moodle task, Action Scheduler action) drains its own queue per tick: it passes a receiver over the host queue to `WorkerFactory::run()` with `stopWhenIdle: true`.

- The receiver is Symfony's `TransportInterface` (receiver and sender: retries are sent back through it; the kit hook is `createReceiver(): TransportInterface`) and does not yield a message whose delay has not passed.
- A failure transport that is a `ListableReceiverInterface` is named in `MessengerOptions::$failureTransport`.
- The task never rethrows, except when the retry or failure send fails (the original stays unacknowledged and is redelivered) or when the host cannot boot the product (it rethrows and logs one `critical` line).
- An undecodable row is rejected by the receiver and logged; it must not stop the tick.

Prove it in the host's own suite by extending `Middag\Framework\Bus\Conformance\HostReceiverConformanceTestCase` and `HostTaskFailureSemanticsConformanceTestCase`, and supplying the hooks (see the class docblocks).

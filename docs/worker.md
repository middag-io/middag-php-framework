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

A schedule needs a place for its turn and for its state, so that it has one run at a time and one run after the time lost while no worker was running. Say it with the `schedule` option of `StandaloneApp`. It needs `symfony/lock`:

```php
use Middag\Framework\Runtime\ScheduleOptions;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;

schedule: new ScheduleOptions(new LockFactory(new PdoStore($dsn)), new PdoAdapter($dsn)),
```

- **A lock on files serves one server only.** `FlockStore` is enough for an application with one server. With two, each one would run every schedule: use a store that they share, such as the database or Redis. The same is true for the state.
- The state is a cache that a deploy does not empty. Without it, what was due while the worker was off is forgotten.
- A time that comes while the run before did not end is skipped, with a warning in the log. A run has the turn until it ends. Where PHP has `pcntl`, the worker renews it at each 60 seconds, up to the total time of the type; without it, a run of more than 1 hour asks for time with `DeliveryTimeInterface::extend()`.
- When the process dies in the middle, the turn comes back at once with a store that sees it, such as `FlockStore`, and in 1 hour with the others.
- A command that is sent to a queue keeps its turn until the work ends ([A recurring command that goes to a queue](#a-recurring-command-that-goes-to-a-queue)).

To run one now, by hand and in the same turn:

```sh
bin/console middag:recurring:run PruneCommand --by=ana
```

Over a run that did not end it does nothing and answers 3. The log says who asked: `--by`, or the system account. When a class is declared more than once, the command lists each declaration with its id, and `PruneCommand#1f2e3d4c` names one.

### A recurring command that goes to a queue

With `#[RecurringCommand(..., transports: 'async')]` the schedule only sends the command, and a worker of the queue runs it. The next run does not start while that one waits in the queue, runs, or waits for another attempt. The one that is skipped leaves a warning in the log.

- **The turn ends** when the work ends or fails for the last time. A run that could not be sent gives it back at once.
- **Work that is lost loses the turn by its time:** the total time of the type (`#[Delivery(deadlineSeconds:)]`), and 24 hours at the most. Each news of the work starts that time again: a worker received it, or it is tried again. So work that is tried for days keeps its turn. From the moment a worker has it, the turn lasts 1 hour at the least. When it ends this way, the log says `ended by its time`: look for the message in the queue.
- **When the worker dies in the middle,** nobody gives the turn back at once. The next run waits until the queue delivers the message again and the work ends, or until the turn ends by its time: so 1 hour at the least, also for a type with a total time of 1 minute. Meanwhile each run that is skipped leaves its warning, and the end by time leaves `ended by its time`.
- **Keep a worker on the queue.** A run that waits more than that time with no worker loses its turn too. So with no worker a new run enters the queue each time that the time of the type passes, not one alone, and all of them run when a worker comes back.
- **The turn is in the state of `ScheduleOptions`, which is a cache.** When that cache is emptied, the turn is lost, and a second run may start over one that did not end. Use for it a pool that nothing else empties, such as a table of its own, and leave it out of the clearing of a deploy. When you have to empty it, stop the workers of the schedule and wait for the queue to be empty before.
- **What a person repeats takes the turn too.** `messenger:failed:retry` over a run that did not end repeats nothing, says so and answers 3, and the message stays in the failures as it was. The schedule waits for the repeated one in the same way. A time that passed meanwhile is skipped only for the schedule whose command ran, and only when it ran well. When the store of the locks does not answer at the end, the work was done and the message stays in the failures: to repeat it runs it again. A failure that does not say its schedule takes the turn of each one that gives the same command, or of all of its class. With Symfony 8, `--redispatch` is refused for a recurring command: in the queue it would have no turn.
- **A worker on the failure transport takes no turn.** `messenger:consume failed` runs each message beside whatever is going on. Repeat a recurring command with `messenger:failed:retry`.
- `middag:recurring:run` answers 3 while a run is in the queue.

This holds for the runs that a schedule starts. What your own code dispatches, with the same class, has no turn.

## Delivery is at least once

A message is delivered at least once, so a handler can run more than once for the same message. It runs again from the start when:

- the handler throws, and the transport's retry strategy has retries left;
- the worker dies after the handler did its work and before the message was acknowledged;
- the handler takes longer than the `redeliver_timeout` of `doctrine://` (3600 seconds by default) and nothing renews its message ([A handler that runs for long](#a-handler-that-runs-for-long)), so another worker receives the same message while the first still runs;
- someone runs `messenger:failed:retry`.

A handler that charges or notifies would do it twice. Make the effect safe to repeat in one of two ways:

- write an effect that gives the same result when repeated, such as setting a status instead of adding to a total, or sending the service an idempotency key taken from the id of the fact;
- record the effect under a unique key in the database, and stop when the key is already there.

**A handler may say when to try again.** `RecoverableMessageHandlingException` takes `retryDelay`, in milliseconds, and it takes the place of the wait of the transport, also when it is shorter. When another system asks for 5 seconds, keep your own minimum: `retryDelay: max(30_000, $asked)`.

**A lost delivery is a failed attempt.** When a worker dies, or takes longer than `redeliver_timeout`, `doctrine://` offers its message again once that time has passed. The next worker counts a failed attempt and sends the message again with the retry delay. With no retry left, the log says that the work may have run, and the message goes to the failure transport, where `messenger:failed:show` names a `LostDeliveryException`. A message that brings its worker down each time therefore stops after `max_retries`.

- The first worker, if it was only slow, no longer owns the message: when it ends, it does not remove it and sends no retry of it.
- A handler that always takes longer than `redeliver_timeout` runs once per attempt, and its message ends in the failure transport. It happens only where nothing renews the message ([A handler that runs for long](#a-handler-that-runs-for-long)). There, set `redeliver_timeout` above the longest handler.
- A message being retried from the failure transport is not counted. It stays there until it is handled or removed.

## Where to dispatch

**A queue in the same database: dispatch inside the transaction that writes the fact.** The row of the fact and the row of the message commit together, or neither does. Dispatched after the commit, the message is lost with no trace when the process dies between the two.

```php
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;

$database->transaction(function (ConnectionAdapterInterface $database) use ($bus): void {
    $id = $database->insert('orders', ['status' => 'placed']);
    $bus->dispatch(new SendReceipt($id));
});
```

In the standalone composition, `transaction()` and `doctrine://` share one DBAL connection, and `$connection->transactional()` of that connection does the same.

- An application that binds its own `PdoConnectionAdapter` over the PDO of a DBAL connection opens this transaction with `$connection->transactional()`: DBAL does not see one that was opened on the PDO.
- Create the queue table beforehand, with `messenger:setup-transports`. Created on first use, it would be a schema change inside your transaction, and MySQL commits the open transaction on a schema change.
- The message carries ids, not a copy of the data. The handler reads the fact, and ends with no effect when it is not there.

**Mail and HTTP calls: after the commit.** They cannot be rolled back, so run them after the transaction returns, or from the handler of a message dispatched inside it. A queue outside the database, such as Redis or AMQP, does not take part in the transaction either: dispatch to it after the commit.

Decision: [FW-013](decisions/FW-013-repository-persistence-boundary.md).

## Reading a failure

`messenger:failed:show` prints the class and the code of the exception, and a fixed message with a reference:

```
message.failed: The message failed. The detail is in the log, under the reference 3f9c0a1be27d.
```

The text of the exception, its previous exceptions and its trace are in the log. Search it for the reference: one message keeps the same reference in every attempt. The logged text goes through the secret redactor. It removes what it recognises, so an exception message should still never carry a credential.

- With no PSR-3 logger bound, the text is recorded nowhere. Bind one in production.
- Rows written up to `2.0.0-rc.34` keep the text they have. `messenger:failed:retry` replaces it, also when the retry fails again, and `messenger:failed:remove` deletes the row.
- `messenger:failed:show` and `messenger:failed:retry` with `-vv` write the fields of the message as they are, with the personal data and the secrets that they have. The redactor does not read them. Do not send that output to a log or to a ticket.
- For a row that cannot be decoded, `messenger:failed:show` can print the error it meets while it reads the row, a text that is not stored. This is Symfony's behaviour: 8.1 prints it with `-vv`; 7.4 always prints it, and its Doctrine transport removes that row.

This differs from Symfony, which writes the text in the row. Decision: [FW-008](decisions/FW-008-command-bus-async-job-model.md#deliberate-exceptions).

## Lost work, and work that takes too long

A worker can stop in the middle of a message, and then nobody knows whether the work ran. By default it runs again. A type that must not run twice says so, and its message waits in the failure transport for a person:

```php
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Enum\OnLost;

#[Delivery(onLost: OnLost::Hold, deadlineSeconds: 86400)]
final readonly class ChargeCard implements CommandInterface
```

`deadlineSeconds` is the total time of the work, from its first dispatch to its last try. It is 3 days by default. Past it, the message does not start, and goes to the failure transport. A delay that the sender asked for is not counted.

For a type that you cannot annotate, declare the same in `MessengerOptions::$delivery`, or in the `delivery` option of `StandaloneApp`:

```php
new MessengerOptions(/* ... */, delivery: [VendorMessage::class => new Delivery(OnLost::Repeat)]);
```

A type that is tried again and says nothing about a lost delivery is named once in the log. Declare `OnLost::Repeat` when it is safe to repeat.

### A handler that runs for long

A queue offers a message again when its delivery takes longer than the queue allows (`redeliver_timeout` on `doctrine://`, 1 hour by default).

**Where PHP has `pcntl`, there is nothing to do.** `messenger:consume` renews the message at each 60 seconds while its handler runs, and stops when the total time of the type is over ([`#[Delivery]`](decisions/FW-008-command-bus-async-job-model.md)). Work shorter than a minute never receives the signal. Three things to know:

- PHP attends to the signal between two instructions. One call that blocks for longer than `redeliver_timeout`, such as one query of 2 hours, is not renewed meanwhile.
- An e-mail sent by a local program (`sendmail://`, `native://`) is one of those calls, and it has no limit of its own. A program that does not answer holds the worker, which does not even attend to `SIGTERM`. [Put a limit in the command](standalone.md#9-production).
- The signal ends the wait that is open at that second, and never a work that waits for nothing. A call to another system, a query and a file written with no lock do not see it.

  | The handler waits in | What it sees | What to do |
  | --- | --- | --- |
  | `sleep()`, `usleep()` | It ends early | Compare the clock in a loop |
  | `file_put_contents(..., LOCK_EX)`, with the file in use | `false`, and **nothing is written** | Check the answer, and try again |
  | `flock()`, with the file in use | `false`, without the lock | Check the answer, and try again |
  | `acquire(true)` of a Symfony lock kept in a file | `LockConflictedException` | Try again |
  | `stream_select()`, `pcntl_waitpid()` | `false` and `-1` | Call it again |

- A handler that uses `SIGALRM` for a limit of its own takes the place of the renewal while it runs. The worker takes the signal back for the next message. Do not set a handler of `SIGALRM` when the application starts: it is called at each renewal.

`--keepalive=20` changes the interval, and `--keepalive=0` turns it off.

**Without `pcntl`, or inside Moodle and WordPress,** a handler that works in steps asks for more time between them:

```php
public function __construct(private DeliveryTimeInterface $time) {}

public function __invoke(ImportOrders $command): void
{
    foreach ($this->pages($command) as $page) {
        $this->time->extend(300); // at least 5 more minutes, from now
        $this->import($page);
    }
}
```

On SQLite, ask before a transaction, and not inside it: a transaction that is undone takes the new time back. On MySQL and PostgreSQL the request has a connection of its own.

In a queue without that limit, or in a request, the call does nothing. It does not promise that only one process has the work.

## Extending the transport layer

The framework promises two seams, the same ones Symfony offers; the layout of the built `messenger.transport.<name>` definitions is not one of them, so never rewrite their arguments.

**Add options to a transport.** Declare them in `TransportOptions`. The factory that builds the transport receives them unchanged, plus `transport_name`:

```php
new MessengerOptions(
    transports: [
        'async' => new TransportOptions('redis://%env(REDIS_HOST)%', options: ['stream' => 'plugin_a', 'group' => 'workers']),
        'failed' => new TransportOptions('doctrine://default?queue_name=failed'),
    ],
    failureTransport: 'failed',
);
// The redis factory gets ['stream' => 'plugin_a', 'group' => 'workers', 'transport_name' => 'async'].
```

Option values are written into the dumped container: put a credential in the DSN or in an environment variable, never in the options.

**Add a transport factory.** A service that implements `TransportFactoryInterface` is tagged `messenger.transport_factory` by autoconfiguration (or by hand), and the chain hands it every DSN its `supports()` accepts.

**Decorate the factory.** Decorate `messenger.transport_factory`, as in Symfony. The decorator receives every transport creation, for every factory of the chain, before the chain picks one; it may choose the DSN at run time or add options, then delegate:

```php
use Symfony\Component\DependencyInjection\Reference;

$container->register(BrokerSelectingFactory::class)
    ->setDecoratedService('messenger.transport_factory')
    ->setArguments([new Reference('.inner')]);
```

```php
final class BrokerSelectingFactory implements TransportFactoryInterface
{
    public function __construct(private readonly TransportFactoryInterface $inner) {}

    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        if ($options['transport_name'] === 'async') {
            $dsn = getenv('QUEUE_DSN') ?: $dsn;
        }

        return $this->inner->createTransport($dsn, $options, $serializer);
    }

    public function supports(string $dsn, array $options): bool
    {
        return $this->inner->supports($dsn, $options);
    }
}
```

The contract tests are `tests/Bus/MessengerSeamsContractTest.php`.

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
- The task never rethrows, except when the retry or failure send fails (the original stays unacknowledged and is redelivered) or when the host cannot boot the plugin (it rethrows and logs one `critical` line).
- An undecodable row is rejected by the receiver and logged; it must not stop the tick.

Prove it in the host's own suite by extending `Middag\Framework\Bus\Conformance\HostReceiverConformanceTestCase` and `HostTaskFailureSemanticsConformanceTestCase`, and supplying the hooks (see the class docblocks).

## Durable failure transport contract

A host queue needs a failure transport that keeps a failed message until it is retried or removed. A host adapter checks this at compile time, before any transport exists, so the contract is on the factory:

- The factory implements `Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface` and declares its scheme through the static `durableScheme()` (such as `moodle-failed://`). It is registered with the tag `messenger.transport_factory`.
- The transport it creates is a `TransportInterface`, a `ListableReceiverInterface` and a `MessageCountAwareInterface`, which `messenger:failed:show`, `messenger:failed:retry` and `messenger:failed:remove` need. A failure outlives the process that kept it, and a retry that fails keeps it: the message is sent again with its delay, and then the copy that was retried is acked or rejected.
- An adapter's compiler pass asks `Middag\Framework\Bus\DependencyInjection\DurableFailureTransports::isDurable($container, $dsn)` about the failure transport of each host queue. A DSN whose scheme no durable factory declares, `sync://` and `in-memory://` included, is not durable.

Prove the transport side by extending `Middag\Framework\Bus\Conformance\DurableFailureTransportConformanceTestCase`. The failure transports of the Moodle and WordPress adapters implement the contract, and a plugin may bring its own.

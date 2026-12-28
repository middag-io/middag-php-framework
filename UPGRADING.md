# Upgrading

Stable support applies from `2.0.0`, the first supported release of
`middag-io/framework`. Each section below covers an upgrade between two
supported releases.

## Between release candidates of 2.0.0

A release candidate has no support promise. This section says what a project
that already runs one has to look at.

### To 2.0.0-rc.41

**A handler that runs for long can ask for more time.** `DeliveryTimeInterface`
is a service of the bus: `extend(300)` keeps the message in hand for at least 5
more minutes, and does nothing where the queue has no limit. On `doctrine://`,
`Worker::keepalive()` now also accepts more than the `redeliver_timeout`.

What to do: nothing. A handler that raised `redeliver_timeout` only for itself
can call the service instead. A host receiver takes part when it implements
Symfony's `KeepaliveReceiverInterface`.

**Each type of message says what happens when its delivery is lost, and how long
it may take.** `#[Delivery(onLost, deadlineSeconds)]` declares it on the class,
and `MessengerOptions::$delivery` (or the `delivery` option of `StandaloneApp`)
declares it for a class that you cannot change. With no declaration, the work
repeats as today.

What changes with no declaration: work has a total time of 3 days, from its
first dispatch. After it, a message does not start, and goes to the failure
transport. A message that was already in the queue counts from its first
reading, and a delay that the sender asked for is not counted. The log names,
once for each type and process, a type that is tried again and declares nothing.

What to do: declare `OnLost::Hold` on work that must not run twice, such as a
charge, and `OnLost::Repeat` on work that is safe to repeat. Give a longer
`deadlineSeconds` to work that waits for more than 3 days. A host receiver keeps
the `FirstDispatchStamp`; the receiver kit asks for it, and `CommandSerializer`
writes it. An application that wrote its own service under
`messenger.middleware.reject_redelivered_message_middleware` applies the two
rules there.

**An action that the moment does not allow has its own error.**
`MiddagConflictException` is a 409. `MiddagDomainException` stays with 400. In
the body of an error, 409 is now `conflict` and 429 is `rate_limited`; both were
`http_error`.

What to check: a client that looks for `http_error` in an answer of 409 or 429.
A code that an exception declares still comes first.

**A repeated key has its own error.** A write that repeats a primary or a unique
key raises `MiddagDuplicateRecordException`. It extends
`MiddagPersistenceException`, so a `catch` of today still works. Its message no
longer has the text of the database, which is in the `previous`.

What to do: an adapter that implements `ConnectionInterface` raises it too; the
connection kit asks for it. Code that read "Duplicate entry" or "UNIQUE
constraint" in the message catches the class.

**The bus carries who acts, and not only for whom.** While a person acts as
another one, a message now takes the two names and the limit of the entry.
`UserContextResolverInterface` has a second method, `getImpersonation(): ?Impersonation`,
and `UserContextStamp` a second argument, which is optional.

What to do: a class that implements `UserContextResolverInterface` adds the
method, and answers `null` when no person can act as another in the
application. A class that refused to send work during such an entry can answer
with the two names, and with a limit made of identifiers.

What to check: code that applies the stamp when a message is handled. It reads
`getImpersonation()` too, applies the limit, and refuses the message when it
cannot rebuild it. A worker of an earlier version does not read the second
name: it would run the message without the limit, so stop the workers of the
earlier version before the new one sends work.

### To 2.0.0-rc.40

**A lost delivery counts as a failed attempt.** With `doctrine://`, a message
whose worker stopped, or took longer than `redeliver_timeout`, went to its handler
again with no attempt counted, for ever. Now it is sent again with the retry
delay, and goes to the failure transport when it has no retry left. A worker that
lost its message this way no longer removes it.

What to check: a handler that can take longer than `redeliver_timeout` (one hour
by default). It runs once per attempt, and its message ends in the failure
transport. Raise the option above the longest handler, as in
`doctrine://default?redeliver_timeout=14400`, or run
`messenger:consume --keepalive`. With `max_retries` 0, a worker that stops sends
its message to the failure transport.

**`sync://` is refused as a failure transport in production.** A standalone
application with a queue, such as `doctrine://`, and `sync://` as the place for
its failures no longer starts in `prod`. `sync://` keeps nothing: it ran the
failed message again, and a second failure lost it.

What to do: name a transport that keeps the message, such as
`'failed' => 'doctrine://default?queue_name=failed'`.

### To 2.0.0-rc.39

**More names are hidden in the log, and less harmless text.** The keys
`sesskey`, `PHPSESSID`, `MoodleSession`, `sid`, `session`, `session_key`, `hmac` and `sign` are in
the default list, as a field, in a text and in the address of a request.

What to check: a tool that reads these lines.

- `sid` and `hmac` are found as a whole word, and `session` and `sign` as the
  last word of a name: `user_session` is hidden, and `session_count`, `signed_at`
  and `design` are not. A field `session` with the name of a class is
  `[REDACTED]`, and so is an identifier such as `AccountSid`.
- In a text, `session` and `sign` before a colon and one short word of letters
  stay readable: `Session: morning`. With any other value or sign they are
  hidden: `session: 5f2a9c`, `session=abc`.
- `author`, `authenticated`, `token_type` and the number of a counter such as
  `max_tokens` are readable again, as a field and in a text. To hide one of
  them, pass it in `$additionalKeys` of `DefaultSecretRedactor`.

### To 2.0.0-rc.38

**The log hides more.** The logger of a channel (`LoggerFactory`) and the one of
the composition now read the same places: the keys of the context, the text of
the message and the text of each field. The keys `session_id`, `signature` and
`sig` are in the default list, in any spelling.

What to check: a tool that reads these lines.

- The text of a field is read as a message is, and a name is found by a part of
  it, so harmless text can lose a value: `Invalid token: expired` becomes
  `Invalid token: [REDACTED]`.
- A field with a harmless value under one of those names, such as the number of
  a session in `session_id`, is now `[REDACTED]`.
- A text of more than 32 KB in a field is cut there and ends with `[cut]`, and so
  is the message of the logger of a channel. The logger of the composition
  already cut its message.
- A quoted value keeps its quotes: `"api_key":"[REDACTED]"`, and not
  `"api_key":[REDACTED]`.

### To 2.0.0-rc.37

**A caught failure ends the transaction.** Inside
`ConnectionAdapterInterface::transaction()` of `PdoConnectionAdapter` and of
the standalone composition, the first statement that fails ends the
transaction, also when your code catches the exception. No other statement
runs, nothing is saved, and `transaction()` throws that first failure. Before,
on MySQL and SQLite, the rest of the work could be saved.

What to do: look for a `try` around a statement inside `transaction()`.

- A repeated key that may happen is not a failure: write the statement so that
  it accepts it, with `SqlDialectInterface::upsertClause()`, or read before.
- In the standalone composition, put what may fail in a `transaction()` of its
  own inside the first one. It is undone alone, and the outer one goes on.
- Otherwise, catch the exception outside `transaction()`.

**MySQL and MariaDB: a change of table is refused inside `transaction()`.**
`CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME`, `GRANT`, `REVOKE`, `LOCK
TABLES`, `ANALYZE`, `OPTIMIZE`, `FLUSH` and the like commit what came before
them, so the transaction was already broken there. Now they throw `MiddagPersistenceException` before they run. `CREATE
TEMPORARY TABLE` and `DROP TEMPORARY TABLE` are accepted.

What to do: change the tables before or after the transaction. The migration
runners open no transaction and need no change.

**A transaction is opened and closed by `transaction()` alone.** In every
database, `BEGIN`, `START TRANSACTION`, `COMMIT` and `ROLLBACK` are refused as
statements inside it; the ones of a savepoint are accepted. In the standalone
composition, a transaction that your code began on the DBAL connection and did
not close makes `transaction()` throw with nothing saved. Before, it returned
as if it had saved.

**An adapter of your own** has one more clause to pass in
`ConnectionDialectConformanceTestCase`:
`transactionNeverReportsAsSavedWhatAFailedStatementUndid`. After a failed
statement that the work caught, either the rest is saved, or `transaction()`
throws and nothing is.

## From 2.0.0

Each MAJOR release after `2.0.0` adds an entry here: what changed in the
`@api` surface and what a consumer does about it, with the old and the new
symbol. A change that can be deprecated first is announced in a MINOR, as
[`API-STABILITY.md`](API-STABILITY.md) states.

No entries yet.

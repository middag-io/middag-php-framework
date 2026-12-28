---
title: 'Model: own persistence layer with Laravel Model semantics'
status: accepted
date: 2026-03-29
last-updated: 2026-12-28
lang: en
domains: [framework, persistence]
deciders: [leadership]
decision: 'The framework keeps its own Model, query builder and Data-Mapper repositories over ConnectionAdapterInterface. The query builder is mutable with clone(); the Model follows Laravel for events (cancellable event objects over the framework event dispatcher), global scopes, casts and collections; after-commit dispatch is absent by design.'
related: [FW-007, FW-012, FW-016, FW-017, FW-022]
enforced_by:
  mdgstan: []
  docs: []
---

# FW-013: Model: own persistence layer with Laravel Model semantics

## Context

Domain code needs one path to storage that keeps schema details out of the domain. The path has to run on the connection the host already owns (FW-017): Moodle's DML, WordPress's `$wpdb`, or PDO when standalone.

Four existing ORMs and abstractions were considered:

| Option | Verdict | Reason |
|---|---|---|
| `illuminate/database` (Eloquent) | refused | It runs on its own `Illuminate\Database\Connection`, built on a PDO handle. Inside a host that is a second connection, with the same problems as DBAL below. |
| Doctrine ORM | refused | A unit of work, proxies and mapping metadata: far more than the hosts need, on top of the same connection problem. |
| Doctrine DBAL | refused, for the reason below | |
| Active Record only, entities extend the model | refused | Storage details leak into the domain. |
| Own layer over `ConnectionAdapterInterface` | chosen | One layer for every host. |

**Why DBAL is refused.** DBAL 4 ships native `mysqli` and `pgsql` drivers whose connections accept a ready native handle, so it could reuse a handle in principle. In Moodle the handle is a `protected` property of the DML driver (`mysqli_native_moodle_database.php:51`, `pgsql_native_moodle_database.php:62`), reachable only by reflection. Using it directly bypasses the DML:

- the delegated transactions that Moodle tracks in PHP (`moodle_database.php:2700`, `:2724`);
- the `{table}` prefix (`moodle_database.php:182`);
- query counting and logging (`moodle_database.php:446`);
- the read replica (`moodle_read_slave_trait.php`).

Moodle also ships `sqlsrv` and `oci` drivers (`sqlsrv_native_moodle_database.php`, `oci_native_moodle_database.php`) that DBAL's `mysqli`/`pgsql` drivers cannot reuse at all.

In WordPress, reuse of `$wpdb->dbh` would be possible, but it would give a different persistence layer per host. The framework therefore keeps one layer over one seam, and DBAL stays what FW-017 makes it: an optional standalone schema builder.

Laravel's Eloquent semantics are still the right model for the surface. Developers know them, and the demo's domain code uses them. The layer follows Laravel where behaviour is Laravel's, and each difference is listed under Deliberate exceptions.

Four parts of the current layer do not follow Laravel and need one design:

- the query builder is immutable, while the Laravel builder is mutable, and the interface promises reuse "without side effects";
- the Model has no events, so a cancelling validation or an audit hook has no place to attach;
- the Model has no global scopes, and instance persistence runs through `newQuery()`, which would apply them;
- custom casts receive only the value and are never called for null, so a cast that needs the model or reads several columns cannot be written.

## Decision

### Layer and boundary

- The layer is `Model`, `ModelQuery`, `QueryBuilder`, the relations, `AbstractRepository`, `AbstractMapper` and the entity registry. All SQL goes through `ConnectionAdapterInterface` (FW-017). No class under `src/Persistence/` touches PDO, DBAL or `illuminate/*`.
- The `Model` is an infrastructure Active Record for fast writes. Domain code reaches storage only through repositories, which hydrate plain entities through a mapper. No entity or domain class extends `Model`.
- **A repository says how many rows changed (amendment of 2026-12-28).** `RepositoryInterface::save()` and `delete()` return a `WriteResult`: `changed` is the number of rows this call changed, and `newId` the id of a record it created. Until then both returned `void`, so a second delete of the same record read as done, and the id of a new record was lost. `changed` is the count of the connection (FW-017): MySQL and MariaDB count changed rows, so a save with the same values answers 0 there and 1 on PostgreSQL and SQLite. 0 therefore never says why nothing changed.
- By default one transaction writes one aggregate. A transaction that spans aggregates is an exception justified at the call site.
- **Merit rule.** A Laravel Model feature is in the framework when it protects a guarantee (tenant isolation, cancellable validation, safe serialization), keeps the hosts at parity, runs on the connection seam and has a test. A feature that misses one of these is listed under Deliberate exceptions with that reason. Who uses a feature is not part of the test, and there is no standing list of features to close.
- `composer.json` carries no suggestion for `illuminate/database`, because the framework ships no integration with it.
- Caching wraps a repository as a decorator and never lives inside it.

### Query builder

`Middag\Framework\Persistence\Query\QueryBuilder` is mutable, as `Illuminate\Database\Query\Builder` is. Every fluent method changes the receiver and returns `$this`.

```php
interface QueryBuilderInterface
{
    public function clone(): static;   // `clone $this`, as Builder::clone()
}
```

- `QueryBuilder::clone()` returns a copy that no later call on either builder can affect. `__clone()` also clones the nested builders held in groups and unions, and `union()` stores a clone of its argument. Branching a shared base requires `clone()`:

  ```php
  $base = QueryBuilder::on($connection, 'orders')->where('tenant', '=', $tenant);
  $open = $base->clone()->where('status', '=', 'open');
  $paid = $base->clone()->where('status', '=', 'paid');
  ```

- The group closure follows Laravel. `where(Closure $group)` calls the closure with a new `QueryBuilder` on the same table and connection. The return value is ignored. A group that added no condition adds nothing.
- `paginate()`, `count()`, `exists()`, `chunk()`, `lazy()`, `cursor()` and every aggregate leave the caller's builder unchanged. They work on a clone. Laravel clones only for its pagination count and its aggregates: its `paginate()` then calls `forPage()` on the builder itself, and its `chunk()` and `lazy()` call `offset()` and `limit()` on it. The framework deliberately does not (see Deliberate exceptions).
- **A write of the whole table has a name of its own (amendment of 2026-12-28).** `update()` and `delete()` throw a `LogicException` when the caller wrote no condition, on the builder and on `ModelQuery`. `updateAll(array $values): int` and `deleteAll(): int` reach every row on purpose. A group that added no condition is no condition. A condition that a global scope adds is not one of the caller, and still applies to the two calls: "all" is every row that the query reaches. Until then an unconditional call was the bulk path, and a forgotten `where()` changed the whole table.
- Identifier validation does not change: every identifier is checked when the method is called, and values are always bound.
- `for(string $table)`, `compile(): array`, `toSql()` and `getBindings()` stay. `toSql()` and `getBindings()` have Laravel's names and meaning. `for()` (a builder with no connection, whose execution terminals throw) and `compile()` (SQL plus positional bindings) are the framework's own extension, kept for inspection, caching and tests.
- The docblock of `QueryBuilderInterface` states that implementations are mutable and that `clone()` branches them. The builder reference page carries the example above.

`ModelQuery` wraps one builder. It gets a `__clone()` that clones the builder, so a cloned `ModelQuery` is independent.

### Model events

Event names are Laravel's: `retrieved`, `saving`, `saved`, `creating`, `created`, `updating`, `updated`, `deleting`, `deleted`. Each is an object in `Middag\Framework\Persistence\Event`:

| Class | Cancellable | Fires |
|---|---|---|
| `Saving`, `Creating`, `Updating`, `Deleting` | yes | before the write |
| `Saved`, `Created`, `Updated`, `Deleted` | no | after the write |
| `Retrieved` | no | after a row is hydrated into a model |

```php
abstract class ModelEvent { public function __construct(public readonly Model $model) {} }

abstract class CancellableModelEvent extends ModelEvent implements \Psr\EventDispatcher\StoppableEventInterface
{
    public function cancel(): void;
    public function isCancelled(): bool;
    public function isPropagationStopped(): bool;   // same value as isCancelled()
}
```

**Order.** `Model::save()` and `Model::delete()` own the sequence, so a subclass that overrides `performInsert()` or `performUpdate()` still gets the events:

- insert: `saving`, `creating`, write, `created`, `saved`;
- update: `saving`, `updating`, write, `updated`, `saved`;
- delete: `deleting`, write, `deleted`, and `deleted` only when the write removed a row (amendment of 2026-12-28);
- load: `retrieved`, once for each model a query hydrates, after its attributes are set and before the result is returned.

`Retrieved` is not cancellable and is silent under `withoutEvents()`. The hydration path asks the dispatcher whether any listener exists for `Retrieved` once per query (`EventDispatcherInterface::hasListeners()`), so a model with no `retrieved` listener costs one lookup per query and nothing per row.

A cancelled `-ing` event stops the operation before any SQL, and `save()` or `delete()` returns `false`. `delete()` also returns `false` when no row was left to remove (amendment of 2026-12-28). `create()`, `firstOrCreate()` and `updateOrCreate()` go through `save()`, so they fire the same events.

**Cancellation.** PSR-14 gives a listener no useful return value, and `StoppableEventInterface` only stops propagation. The `-ing` events therefore carry state: `cancel()` marks the event, and `isPropagationStopped()` returns the mark, so later listeners do not run. A closure in the Laravel style that returns `false` is wrapped by the registration helpers below, and the wrapper calls `cancel()`. A listener registered directly on the dispatcher calls `cancel()` itself. A return value other than `false` is ignored, and the return value of an `-ed` event is always ignored.

**Registration.** The static helpers have Laravel's names and take a callable: `Model::retrieved()`, `saving()`, `saved()`, `creating()`, `created()`, `updating()`, `updated()`, `deleting()`, `deleted()`. Also `Model::observe(object $observer)` (one method per event name; a method that returns `false` on an `-ing` event cancels it) and `Model::flushEventListeners()`.

- A helper adds a wrapper listener to the dispatcher for the event class, at priority `0`. The wrapper runs the callable only when `$event->model::class === static::class`, as Laravel's `eloquent.creating: Class` names do. A listener is therefore registered on a concrete model class (`Order::creating(...)`). A wrapper registered on an abstract base such as `PluginModel` never matches a concrete model and never runs.
- A listener for every model, or for every model of one plugin, is an ordinary Symfony listener on the event class: `#[AsEventListener]` on `Creating::class`, or a subscriber. It picks the model through `$event->model` (for one plugin, `$event->model instanceof PluginModel`). Order between listeners uses Symfony priorities.
- The helpers need a dispatcher that can add and remove listeners (`Symfony\Component\EventDispatcher\EventDispatcherInterface`). With none, or with a PSR-14 dispatcher that cannot, a helper throws a `LogicException` that names `Model::setEventDispatcher()`. Laravel's helpers silently register nothing, and a lost validation listener is worse than a loud failure.
- `Model` keeps the wrappers it added, per class, so `flushEventListeners()` removes exactly those.

**Transport.** The framework event dispatcher (the Symfony dispatcher that the container registers, with PSR-14 and Symfony Contracts aliases) delivers the events. The Model slot is typed as `Psr\EventDispatcher\EventDispatcherInterface`, and `fireModelEvent()` calls `dispatch($event)`, so the event name is the event class. The kernel sets the slot after the container is compiled and before any module boot callback. With no dispatcher set, a Model fires nothing and persists without events.

**Silence.** `Model::withoutEvents(callable $callback): mixed` runs the callback with a counter raised, so no Model of any class fires an event until it returns. The counter drops in a `finally`. `$model->saveQuietly(): bool` is `static::withoutEvents(fn () => $this->save())`. `delete()` has no quiet form, as in Laravel.

**Mass operations.** `ModelQuery::update()`, `updateAll()`, `delete()`, `deleteAll()` and the raw builder's terminals fire no event, because no model is loaded. The reference page says so. A caller that needs events loads the models and calls `save()` or `delete()` on each.

**Transactions and after-commit.** Events fire inside the surrounding transaction, and a listener that throws aborts the operation (FW-007: callback exceptions are not swallowed). When the operation runs inside `ConnectionAdapterInterface::transaction()`, the throw rolls it back. Laravel's after-commit dispatch (`ShouldDispatchAfterCommit`, a listener's `$afterCommit`) is absent by design. Moodle's delegated transaction offers a plugin no commit hook, and the connection seam cannot promise one on every host. A `created` listener that sends mail or calls an HTTP service therefore runs even if the transaction rolls back later. The caller runs those effects after the outer transaction commits. A message to a queue in the same database is different (amendment of 2026-12-22): dispatched after the commit, it is lost with no trace when the process dies between the two. It is dispatched inside the transaction that writes the fact, on the same connection, so both commit or neither does. [`docs/worker.md`](../worker.md#where-to-dispatch) says how, and which call opens that transaction in the standalone composition. The compatibility page lists this as an absence.

**Process state.** The dispatcher is static state, scoped per plugin slot. It lives in the Model slot of FW-016 (`Persistence/OwnsModelSlot`), which this decision extends with the members it needs: `$globalScopes`, `$listeners` (the wrappers added per class) and `$mutedEvents` (the counter of `withoutEvents()`). `unsetEventDispatcher()` clears the dispatcher and `Model::resetSlot()` clears every member, the new ones included. On Moodle and on WordPress alike, each plugin declares `abstract class PluginModel extends Model { use OwnsModelSlot; }`, sets the dispatcher and the scopes on that class, and registers its listeners on its concrete model classes; the wrappers are kept in the plugin's slot, keyed by the concrete class. The slot is then the plugin's own, and one plugin cannot replace the dispatcher of another: a slot that already holds another dispatcher is replaced with a warning, never with an exception (FW-016). The members are added to the closed list of FW-016 in the same change.

### Global scopes

```php
interface Scope { public function apply(ModelQuery $query, Model $model): void; }   // Laravel's Scope
```

- **Registration.** `Model::addGlobalScope(Scope|string $scopeOrIdentifier, Closure|Scope|null $implementation = null)` has Laravel's shape: a `Scope` is keyed by its class, and a closure needs a string identifier. The class attribute `#[ScopedBy(Scope::class)]` (repeatable, as Laravel's) declares scopes on the class itself, which is the safe form for tenant isolation: a model cannot lose its scope because a boot step did not run. Scopes registered on a class apply to its subclasses.
- **Query entry points.**

  | Method | Scopes | Eager loads from `$with` |
  |---|---|---|
  | `newQuery()` (also `query()`, `find()`, `all()`, `where()` and the relation queries) | applied | yes |
  | `newModelQuery()` | none | no |
  | `newQueryWithoutScopes()` | none | yes |

- **A list that is asked for from outside (amendment of 2026-12-28).** `ListReader` reads one page: 20 rows when nobody says it, 100 at the most, with a last order that does not repeat. `ListOrder` holds the orders that the list declares, by name: a name or a direction that it does not know is ignored, the default holds, and `toArray()` tells the page which one is in use. The library has no list of its own that receives a size, so the product calls them where it answers a screen or another system. A query made inside the program has no largest size.
- **A row lock where the engine has none (amendment of 2026-12-28).** On SQLite, `lockForUpdate()` and `sharedLock()` run the query without the lock: the dialect that `PdoConnectionAdapter` chooses for it writes no clause (`StandardSqlDialect(rowLocks: false)`). The adapter answers `Capability::RowLock` as true on MySQL, MariaDB and PostgreSQL.
- **Where a scope applies.** A scope is applied when a terminal runs, on a clone of the query, so a `ModelQuery` can be inspected and reused. The terminals are `get()`, `first()`, `find()`, `count()`, the aggregates, `exists()`, `value()`, `pluck()`, `paginate()`, `chunk()`, `lazy()`, `cursor()`, `update()`, `updateAll()`, `delete()`, `deleteAll()`, `toSql()` and `toBuilder()`. This is Laravel's `applyScopes()` and `toBase()`.
- **Isolation of the scope's conditions.** The conditions a scope adds are wrapped in their own group, and the conditions that were there before are grouped too when they contain an `or`. A caller's `orWhere()` cannot escape the scope: `where(a)->orWhere(b)` plus a tenant scope compiles to `(a or b) and tenant = ?`. Laravel does the same in `callScope()`. `QueryBuilder` gets two `@internal` methods for it, `countWheres(): int` and `nestWheresFrom(int $count): void`, and a third since the amendment of 2026-12-28, `markWheresAsScope(): void`, so a scope never counts as the caller's condition of a write.
- **Removal.** `ModelQuery::withoutGlobalScope(Scope|string $scope)`, `withoutGlobalScopes(?array $scopes = null)` and `withGlobalScope(string $identifier, Scope|Closure $scope)`. Nothing else turns a scope off.
- **An update writes the dirty attributes only.** `performUpdate()` sends the attributes whose stored form differs from the original, the values read by `newFromBuilder()` or written by the last save, as Eloquent's `getDirty()`. A stale copy therefore does not revert the columns another writer changed after it was read, and a save with nothing dirty runs no SQL and leaves `updated_at` alone. `getDirty()`, `isDirty()`, `getOriginal()` and `syncOriginal()` are public, with Laravel's names.
- **Instance persistence never applies scopes.** `save()`, `delete()`, `performUpdate()`, `fresh()` and `refresh()` use `newModelQuery()` or `newQueryWithoutScopes()` and filter by the primary key. A model that was loaded with `withoutGlobalScopes()` (an administrator reading another tenant's row, say) must be savable, deletable and refreshable. Under a scoped query its `UPDATE` would match zero rows and report success. The insert path goes through a bare builder and has no scope. (Amended on 2026-12-28 for `save()` and `delete()`, by the next item, and for `fresh()` and `refresh()`, by the one after it.)
- **A write by id does not reach a row that the filter hides (amendment of 2026-12-28).** A model keeps, for each global scope, the conditions that it gave when the row was read or created, as text and values, so they come back with a serialized model. Before `save()` or `delete()` writes by id, each scope is asked again.
  - The scope gives the same conditions and the id is the one that was read: the row is written by its id, and a row that left the scope by a change of the model's own, such as a record that was archived, is still written. For the plain columns that a scope compares by `=`, `IN` or `IS NULL`, all joined by `and`, the row must still hold the values that the model last read or wrote, which costs one query and goes in the condition of the write too: a row that somebody else moved to another customer, or took out of the scope, is not written.
  - The scope gives other conditions, such as the ones of another customer in a worker that goes from one to the next, or the id was changed: the row in the database answers. A row that the conditions of now hide raises `MiddagNotFoundException`, with the same text as a row that does not exist, and nothing is written. This has no exception for a record created by the instance or serialized.
  - A model that knows nothing of its row, such as one built from a row by hand, asks the database for every scope of its class. A model that was read with `withoutGlobalScopes()` has no scope to keep.
  - A scope whose values change by themselves, such as one over the time of now, is asked as any other that changed: a row that left it is not written.
  - What this does not see: a condition of another kind (an `or`, a range, an expression, a column of another table) and a column that the model did not read. With such a scope, a row that somebody else changed while the same customer holds the model is written by its id.
- **A `save()` of a row that is gone says so (amendment of 2026-12-28).** When the `UPDATE` counts no row, the row is read again, with a lock, because MySQL also counts none when nothing changed. With no row, `MiddagNotFoundException` is raised, with the text of a row that a scope hides, and `Updated` and `Saved` do not fire. It answered `true`, as Laravel does, and what the person wrote was lost in silence. `delete()` is not the same: what it wanted is already so, and it answers `false`.
- **A record that is read again passes by the filter (amendment of 2026-12-28).** `fresh()` and `refresh()` read with `newQuery()`, under the same scopes as a list. `fresh()` of a row that a scope hides is `null`. `refresh()` of such a row, or of one that is gone, raises `MiddagNotFoundException` and never keeps the old values in silence. Who needs the row with no filter asks for it: `withoutGlobalScopes()->find($key)`.
- **Scopes reach the relations.** Relation queries and eager-load queries come from the related model's `newQuery()`, so that model's scopes apply.
- **A relation query is its parent's.** `Relation::getQuery()` answers a fresh query for the related rows of the relation's parent, constrained to that parent as Eloquent's `addConstraints()` does: `$post->comments()->getQuery()` reads that post's comments only, and a parent without its key gets a query that reads no row. Each call answers a new query, so a clause added to one stays there. Or-conditions added by the caller must be grouped in a closure; an ungrouped `orWhere()` escapes the parent constraint, as in Eloquent (`WHERE writer_id = ? OR title = ?`). `getResults()` runs the same constrained query. Eager loading keeps constraining the relation's own query to the batch of parents.

### Local scopes

- A local scope is a method `scopeName(ModelQuery $query, ...$parameters)` on the model, called as `$query->name(...$parameters)` through `ModelQuery::__call()`. The scope runs on the receiver when it is called, and the call returns the same `ModelQuery`.
- The conditions a local scope adds are wrapped in their own group, and the conditions that were there before are grouped too when they contain an `or`, as for a global scope. A local scope with an `orWhere()` cannot escape into the caller's conditions. Laravel does the same: `callNamedScope()` goes through `callScope()`.
- A local scope is never applied by `newQuery()`; only a caller applies it. A global scope is the form for a condition that must always hold.
- The `#[Scope]` attribute on a method without the `scope` prefix is not carried over (see Deliberate exceptions).

### Casts

`Middag\Framework\Persistence\Contract\CastsAttributes` replaces `CastInterface`. It has the signature of Laravel's `Illuminate\Contracts\Database\Eloquent\CastsAttributes`:

```php
interface CastsAttributes
{
    /** @param array<string, mixed> $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed;

    /** @param array<string, mixed> $attributes
     *  @return mixed|array<string, mixed>  a scalar for the cast's own column, or an array for several columns */
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed;
}
```

- A custom cast is called for every read and every write of its key, **including null**, and also when the key is not in the attributes (value `null`). A cast that builds one value from several columns (a money object over `amount` and `currency`) has no column of its own and depends on that.
- `$attributes` is the model's attribute array at the time of the call.
- `set()` runs at assignment (`$model->money = new Money(...)`, `setAttribute()`, `fill()`). A scalar return becomes the value of `$key`. An array return is merged into the model's attributes with `array_replace`, as Laravel's `setClassCastableAttribute()` does with the result of `normalizeCastClassResponse()`. A read before `save()` therefore sees the stored form, and a cast over several columns reads the columns that the assignment wrote. `get()` always receives stored values, never the object that was assigned.
- The built-in casts keep their fixed path, and null still passes through them: `int`, `float`, `bool`, `string`, `array`, `json`, backed enums and the date casts. `datetime`, `immutable_datetime` and `date` return a `DateTimeImmutable` (`date` at 00:00:00 and stored as `Y-m-d`), and `timestamp` reads and writes Unix seconds as an `int`.
- **An instant is kept in UTC, and a day is kept as a day (amendment of 2026-12-28).** `datetime`, `immutable_datetime` and the two columns of `$timestamps` are converted to UTC when they are written, and the text that is read is in UTC. An object and a text that names its zone say their own zone; a text that names none is in UTC, and not in the zone of the server. `date` is the calendar day that the value says in its own zone. It is never converted, and it reads as 00:00 in UTC. Until then an instant was written with the hour of its own zone and read in the zone of the server, so one that came from another zone came back hours away. Rows that are already recorded are not changed.
- **An exact number (amendment of 2026-12-28).** `decimal:N`, as in Laravel, gives a text with N decimal places and never a float, and writes the same text. It works on the digits, with no extension, and rounds a half away from zero, as MySQL and PostgreSQL do. A value that is not a number is refused. SQLite has no type that is exact and also sorts and compares numbers, so a `decimal` column stays `REAL` there and keeps about 15 digits; a text column would keep every digit and give a wrong order.
- In `toArray()` and JSON, `datetime`, `immutable_datetime` and `date` serialize as a UTC ISO-8601 string with microseconds (`Y-m-d\TH:i:s.u\Z`) through an overridable `serializeDate()`, as Laravel's `HasAttributes::serializeDate()` does; `timestamp` stays an int.
- Instances are built once per class through the bound container (`Model::setCastResolver()`), or with `new`.

### Collections

`Middag\Framework\Persistence\Collection` is the framework's own ordered, immutable collection. It implements `Countable`, `IteratorAggregate`, `ArrayAccess` (read only) and `JsonSerializable`.

- Methods: `all()`, `count()`, `isEmpty()`, `isNotEmpty()`, `first(?callable $filter = null, mixed $default = null)`, `last()`, `map()`, `filter()`, `each()`, `reduce()`, `pluck()`, `keyBy()`, `groupBy()`, `values()`, `contains()`, `find()`, `modelKeys()`, `load(string ...$relations)`, `toArray()`.
- **Parity.** A method with a Laravel name behaves as the Laravel method of that name, one method at a time:
  - `map()` and `filter()` preserve keys; the callback receives `($item, $key)`; `filter()` without a callback drops falsy items; `values()` reindexes;
  - `each()` calls the callback with `($item, $key)`, stops when it returns `false`, and returns the same collection;
  - `contains()` takes a callable, a value, a key and a value, or a key, an operator and a value; on a collection of models a scalar matches an item's primary key and a model matches by class and key (`Eloquent\Collection::contains`); other items compare loosely;
  - `find()` is the model collection's: it takes a primary key or a model, returns the model or the default, and returns a collection for an array of keys;
  - `pluck($value, $key = null)` returns a `Collection`, reads dotted paths, and keys the result by `$key` when it is given;
  - `first()` returns the default when nothing matches, and `reduce()` takes an initial value.
- `Model::newCollection(array $models): Collection` is the hook, as Laravel's `newCollection()`, so a model can return a subclass.
- It is returned by `Model::all()`, `ModelQuery::get()` (and the `chunk()` callback), `HasMany`, `BelongsToMany` results and every relation that holds many models. `hasOne` and `belongsTo` still give a model or null.
- `Model::toArray()` and `jsonSerialize()` serialize loaded relations: a model through its own `toArray()`, a collection through `Collection::toArray()`, always honouring `$hidden`. A model that is already being serialized in the current call serializes as its attributes only, so a cycle between a parent and its children ends. The Inertia props of a response therefore carry loaded relations.
- The raw `QueryBuilder` keeps returning `list<array<string, mixed>>` from `get()` and the other row terminals. Laravel's builder returns `Illuminate\Support\Collection<int, stdClass>`. The difference is in the element (an array, not a `stdClass`) and in the container (a plain list, not a Collection). The reference page says both.

## Symfony/Laravel reference

Symfony is relevant only to event transport (the Model has no Symfony counterpart: Symfony ships no ORM). The rest follows Laravel. Versions: `symfony/event-dispatcher` v7.4.17 and v8.1.5, `symfony/event-dispatcher-contracts` v3.8.1 in both, `psr/event-dispatcher` 1.0.0, `laravel/framework` v13.45.0 (paths below are under `Illuminate/`), `doctrine/dbal` 4.6.0 in both trees, Moodle 4.5 (`MOODLE_405_STABLE`, build 4.5.15+ of 2026-10-30).

| Behaviour | Reference |
|---|---|
| `dispatch($event, $name)`; name defaults to the event class | Symfony `EventDispatcher.php` 7.4 and 8.1 `:45`, `:47`; Contracts `EventDispatcherInterface.php` `:32` |
| Propagation check before each listener: a cancelling listener stops the next ones | Symfony `EventDispatcher.php` `callListeners()` 7.4 and 8.1 `:198`, `:203-204` |
| `addListener()` and `removeListener()` live on the Component interface, not on Contracts or PSR-14 | Symfony `EventDispatcherInterface.php` 7.4 and 8.1 `:31`, `:44` |
| `hasListeners()` on the Component interface | Symfony `EventDispatcherInterface.php` 7.4 and 8.1 `:65`; `EventDispatcher.php` `:111` |
| `#[AsEventListener]` on a class or a method, repeatable | Symfony `Attribute/AsEventListener.php` 7.4 and 8.1 `:19-20` |
| `StoppableEventInterface::isPropagationStopped()` | `psr/event-dispatcher` `StoppableEventInterface.php` `:13`, `:25` |
| Mutable builder; `clone()` is `return clone $this` | `Database/Query/Builder.php` `clone()` `:4927`; `toSql()` `:3524`; `getBindings()` `:4705` |
| Group closure: new builder from `forNestedWhere()`, return ignored, empty group adds nothing | `Query/Builder.php` `where()` `:958-959`, `whereNested()` `:2128`, `forNestedWhere()` `:2140`, `addNestedWhereQuery()` `:2152-2154` |
| Raw builder returns `Collection<int, stdClass>` | `Query/Builder.php` `get()` `:3626-3634` |
| Counting for pagination and aggregates on a clone | `Query/Builder.php` `paginate()` `:3691`, `runPaginationCountQuery()` `:3808-3829`, `aggregate()` `:4145-4150`, `cloneWithout()` `:4937` |
| `paginate()` applies `forPage()` to the builder itself | `Query/Builder.php` `paginate()` `:3699`, `forPage()` `:3274-3276`; `Eloquent/Builder.php` `paginate()` `:1179`, `:1188` |
| `chunk()` and `lazy()` change the builder (`offset()`/`limit()` on `$this`) | `Concerns/BuildsQueries.php` `chunk()` `:40`, `:58`; `lazy()` `:254`, `:277` |
| Event order in `save()`, `performUpdate()`, `performInsert()`, `finishSave()`, `delete()` | `Eloquent/Model.php` `:1430`/`:1439`, `:1544`/`:1549`, `:1630`/`:1636`, `:1527`/`:1529`, `:1810`/`:1825`, `:1839` |
| `saveQuietly()`, `withoutEvents()` | `Eloquent/Model.php` `:1419`; `Eloquent/Concerns/HasEvents.php` `:447` |
| `retrieved` among the observable events, and its helper | `Concerns/HasEvents.php` `getObservableEvents()` `:135`, `retrieved()` `:272` |
| Registration, `false` halts, silent when no dispatcher | `Concerns/HasEvents.php` `registerModelEvent()` `:189`, `fireModelEvent()` `:205`, `creating()` `:327`, `observe()` `:74`, `flushEventListeners()` `:381` |
| Dispatcher slot | `Concerns/HasEvents.php` `getEventDispatcher()` `:413`, `setEventDispatcher()` `:424`, `unsetEventDispatcher()` `:434` |
| Mass `update()` and `delete()` go to the base builder, no model event | `Eloquent/Builder.php` `update()` `:1327`, `delete()` `:1569` |
| After-commit exists in Laravel | `illuminate/events` `Events/Dispatcher.php` `:301`, `:610`; `Database/Concerns/ManagesTransactions.php` `afterCommit()` `:368` |
| Scope entry points | `Eloquent/Model.php` `newQuery()` `:1922`, `newModelQuery()` `:1932`, `registerGlobalScopes()` `:1955`, `newQueryWithoutScopes()` `:1969` |
| Instance persistence without scopes | `Eloquent/Model.php` `setKeysForSaveQuery()` `:1607`, `performDeleteOnModel()` `:1900`, `fresh()` `:2157`, `refresh()` `:2174` |
| Scopes applied at terminals, on a clone | `Eloquent/Builder.php` `applyScopes()` `:1646`, `toBase()` `:2101`, `get()` `:926` |
| Scope conditions grouped | `Eloquent/Builder.php` `callScope()` `:1686`, `addNewWheresWithinGroup()` `:1729` |
| Scope removal | `Eloquent/Builder.php` `withGlobalScope()` `:202`, `withoutGlobalScope()` `:219`, `withoutGlobalScopes()` `:238` |
| Scope registry and attribute | `Eloquent/Concerns/HasGlobalScopes.php` `resolveGlobalScopeAttributes()` `:32-52` (inherits from the parent class), `addGlobalScope()` `:63`, `getGlobalScopes()` `:149`; `Eloquent/Scope.php` `apply()` `:17`; `Eloquent/Attributes/ScopedBy.php` `:8` |
| Local scopes are grouped like global ones | `Eloquent/Builder.php` `scopes()` `:1618`, `callScope()` `:1686`, `callNamedScope()` `:1715`; `Eloquent/Model.php` `callNamedScope()` `:2070` |
| Cast contract | `illuminate/contracts` `Database/Eloquent/CastsAttributes.php` `get()` `:22`, `set()` `:33` |
| Class casts run for null; only primitive types short-circuit | `Eloquent/Concerns/HasAttributes.php` `castAttribute()` `:853-857`, `getClassCastableAttributeValue()` `:925` |
| `set()` runs at assignment; result: array merged, scalar keyed by attribute | `Concerns/HasAttributes.php` `setClassCastableAttribute()` `:1278`, `normalizeCastClassResponse()` `:2074` |
| Date casts: `date`, `immutable_datetime`, `timestamp` | `Concerns/HasAttributes.php` `castAttribute()` `:893-904` |
| Collection parity: `map()` keeps keys and passes `($item, $key)`; `filter()`; `each()` stops on `false`; `contains()` forms; `pluck()`; model `find()` | `illuminate/collections` `Collection.php` `map()` `:843`, `filter()` `:436`, `contains()` `:207`, `pluck()` `:830`; `Arr.php` `map()` `:863`; `Traits/EnumeratesValues.php` `each()` `:272`; `Eloquent/Collection.php` `find()` `:32` |
| Collection hook and class | `Eloquent/HasCollection.php` `newCollection()` `:26`; `Eloquent/Collection.php` `:19`, `load()` `:96`; `Eloquent/Builder.php` `get()` `:926-940` |
| Relations serialized with the model | `Eloquent/Model.php` `toArray()` `:2101`; `Concerns/HasAttributes.php` `relationsToArray()` `:391` |
| Eloquent runs on a PDO-based connection | `Database/Connection.php` `__construct()` `:249` |
| DBAL drivers take a native handle | `doctrine/dbal` 4.6.0 `Driver/Mysqli/Connection.php` `:23`, `Driver/PgSQL/Connection.php` `:27` |
| Moodle DML: protected handle, prefix, query count, delegated transactions with no plugin commit hook | Moodle 4.5 `lib/dml/mysqli_native_moodle_database.php` `:51`; `pgsql_native_moodle_database.php` `:62`; `moodle_database.php` `:182`, `:446`, `:2700`, `:2724-2753` (the only commit calls are to Moodle's own event and message managers, `:2752-2753`) |

Symfony 7.4 and 8.1 behave the same for every row above: the line numbers are equal.

## Deliberate exceptions

- **The raw builder returns a list of arrays.** Laravel returns `Collection<int, stdClass>`. The framework's rows are arrays everywhere on the connection seam, and a Collection of `stdClass` would add a second row shape.
- **The `ModelQuery` and the builder are a subset of Laravel's.** `paginate(int $page, int $perPage): Page` takes the page first and returns the framework's `Page`, not a paginator. `ModelQuery::pluck()` returns an array, as the raw builder does. The reference page lists the subset.
- **`Page::items()` stays a list.** `Page` is shared with raw rows and is not a model collection.
- **The group closure receives a `QueryBuilder`**, also on a `ModelQuery`. Laravel passes the Eloquent builder, so a group can call local scopes. Here a group is plain conditions.
- **Events fire in `save()` and `delete()`**, not inside `performInsert()` and `performUpdate()` as in Laravel, so a subclass that overrides the seams keeps its events.
- **`deleted` fires, and `delete()` answers `true`, only when a row left (amendment of 2026-12-28).** Laravel does both also when the row was already gone. A listener of `Deleted` writes history and tells others, and whoever calls has to know that nothing was deleted.
- **`updating` and `updated` fire on every update.** The Model has no dirty tracking, and `performUpdate()` always writes. Laravel skips both when nothing changed.
- **Events not carried over.** `replicating` fires inside `replicate()` on a copy that is not persisted, so it guards no write and no invariant, and `replicate()` is a plain copy. The soft-delete events (`restoring`, `restored`, `forceDeleting`, `forceDeleted`) need soft delete, which the framework does not ship. `booting` and `booted` need Laravel's boot machinery.
- **No `$dispatchesEvents` map and no `#[ObservedBy]`.** The event classes are already typed. An observer is an object passed to `observe()`, resolved by the component from its container.
- **A listener return value is not a halt, except `false`.** Laravel's `until()` stops at the first non-null response. Here only `cancel()` or `false` on an `-ing` event stops, and only an `-ing` event can be cancelled.
- **Registration helpers fail without a dispatcher.** Laravel ignores the call.
- **No after-commit dispatch** (`ShouldDispatchAfterCommit`, a listener's `$afterCommit`). The reason is the Moodle delegated transaction, above.
- **`addGlobalScope()` applies to subclasses.** Laravel keys the registry by exact class for `addGlobalScope()`. Its `#[ScopedBy]` attribute already inherits from the parent class (`resolveGlobalScopeAttributes()`), so the difference is for `addGlobalScope()` only. Inheriting is the safer default for a tenant scope declared on a base model.
- **A scope closure needs a string identifier.** Laravel keys an anonymous closure by `spl_object_id()`, which cannot be removed later.
- **Date casts write and read in UTC (amendment of 2026-12-28).** Laravel writes with the zone of the value and reads in the zone of the application, which is one more setting that has to be the same in every process.
- **Casts have no object cache and no `Cast:argument` strings.** Laravel caches the object it was given or returned and writes mutations back on save. Here `get()` runs on every read, and changing the returned object does not change the model.
- **Date casts return `DateTimeImmutable`.** Laravel returns a mutable `Carbon`, and has a mutable `datetime` next to `immutable_datetime`; both names return the immutable class here.
- **No `#[Scope]` attribute on local scopes.** Only the `scope` prefix names a local scope. No `CastsInboundAttributes`, `Castable` or comparison contracts.
- **The `Collection` is immutable and a subset.** Laravel's collection is mutable and has a much larger method set. The list above is closed by the merit rule, and each listed method follows the parity rules above.
- **Relation keys in `toArray()` are the relation name as written.** Laravel snake-cases them by default.
- **`paginate()`, `chunk()`, `lazy()` and `cursor()` do not change the builder.** Laravel's `paginate()` applies `forPage()` to the receiver, and its `chunk()` and `lazy()` set offset and limit on it. Here they page on a clone, so a caller can keep using the builder after the terminal.
- **`union()` stores a clone.** Laravel keeps a reference to the argument.
- **A scope's conditions are grouped only when they contain an `or`, and the group joins with `and`.** Laravel's `groupWhereSliceForScope()` groups the same way but joins with the slice's first boolean, which would let a scope that starts with `orWhere()` escape. A flat condition such as `tenant = ?` stays flat.
- **A registered callable receives the model only.** Laravel's listeners do the same. A listener that needs `cancel()` registers on the dispatcher and receives the event object.
- **`withoutEvents()` silences the slot of the class it is called on**, not every Model of the process: `PluginModel::withoutEvents()` mutes that plugin and `Model::withoutEvents()` mutes the default slot.
- **`retrieved` also fires for `fresh()` and `refresh()`**, because both read through `ModelQuery`, as in Laravel.
- **Mass `update()` and `delete()` fire no event**, and the reference page for the Model says so. The compatibility page lists after-commit dispatch as an absence.
- **`update()` and `delete()` refuse a query with no condition of the caller (amendment of 2026-12-28).** Laravel runs both on the whole table. Here that is `updateAll()` and `deleteAll()`.
- **The refusal of an unconditional record delete, `delete([])`,** is checked on `PdoConnectionAdapter::delete()`. `QueryBuilder::delete()` takes no argument and has the refusal above. The operator allowlist belongs to the builder; the adapter's record methods take equality maps only.

- **`save()` and `delete()` ask the scopes that the model was read under (amendment of 2026-12-28).** Laravel's `setKeysForSaveQuery()` filters by the key alone. A scope here is also the filter of a customer, and a record that is kept while the customer changes would write the row of the other one.

- **`fresh()` and `refresh()` apply the global scopes, and `refresh()` of a missing row throws (amendment of 2026-12-28).** Laravel reads both with `newQueryWithoutScopes()`. A row that a list would not show is not shown by reading it again.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Persistence code uses only the connection seam: no PDO, DBAL or `illuminate/*` under `src/Persistence/` | `tests/Architecture/PersistenceUsesConnectionSeamTest` | coded |
| Repository and mapper path | `tests/Persistence/Repository/AbstractRepositoryTest` | coded |
| `save()` and `delete()` of a repository count the rows of this call and answer the new id | `tests/Persistence/Repository/AbstractRepositoryTest`, `tests/Database/Matrix/RepositoryWriteMatrixTest` | coded |
| A `Model::delete()` that removed no row answers `false` and fires no `Deleted` | `tests/Persistence/ModelEventsTest` (`aDeleteThatRemovedNoRowAnswersFalseAndFiresNoDeleted`) | coded |
| No entity or domain class extends `Model` | `tests/Architecture/NoEntityExtendsModelTest` | coded |
| `composer.json` has no `illuminate/database` suggestion | `tests/Tooling/ComposerSuggestTest` | coded |
| Builder is mutable; `clone()` branches; nested builders and `union()` arguments are independent | `tests/Persistence/Query/QueryBuilderMutabilityTest` | coded |
| A list accepts only the orders that it declares, and says the one in use | `tests/Persistence/Query/ListOrderTest` | coded |
| A list asked for from outside has a largest size and an order that never ties | `tests/Persistence/Query/ListReaderTest` | coded |
| `lockForUpdate()` and `sharedLock()` run on SQLite, and keep the row on a server | `tests/Persistence/Query/QueryBuilderTest`; `tests/Database/Matrix/QueryBuilderMatrixTest` | coded |
| `paginate`, `count`, `exists`, `chunk`, `lazy`, `cursor` and aggregates leave the caller's builder unchanged | `tests/Persistence/Query/QueryBuilderMutabilityTest` (`terminalsLeaveTheBuilderUntouched`) | coded |
| Group closure: new builder, return ignored, empty group adds nothing | `tests/Persistence/Query/QueryBuilderGroupTest` | coded |
| `for()`, `compile()`, `toSql()`, `getBindings()`; execution terminals throw without a connection | `tests/Persistence/Query/QueryBuilderTest` (`testGetBindings`, `testOffModeTerminalsThrow`) | coded |
| Identifier validation unchanged | `tests/Persistence/Query/QueryBuilderIdentifierTest` | coded |
| Event order for insert, update and delete; `create()`, `firstOrCreate()` and `updateOrCreate()` fire them | `tests/Persistence/ModelEventsTest` | coded |
| `retrieved` fires once per hydrated model, cannot cancel, is silent under `withoutEvents()`, and costs no per-row lookup without a listener | `tests/Persistence/ModelEventsTest` (`retrievedFiresOncePerHydratedModelAndCannotCancel`, `retrievedIsSilentUnderWithoutEvents`, `retrievedCostsOneListenerLookupPerQueryAndNothingPerRow`) | coded |
| `-ing` events cancel through `cancel()` and through a closure returning `false`; the write does not run; later listeners do not run | `tests/Persistence/ModelEventsTest` (`savingReturningFalsePreventsTheInsert`, `creatingWithCancelPreventsTheInsertAndStopsLaterListeners`, `deletingCanBeCancelledAndKeepsTheRow`) | coded |
| Per-class helpers fire for the exact class only (a helper on an abstract base never runs); a listener on the event class hears every model, and with `instanceof PluginModel` every model of one plugin (the test adds the listener to the dispatcher, which is what `#[AsEventListener]` compiles to; the attribute wiring is the kernel's); priorities order them | `tests/Persistence/ModelEventRegistrationTest` | coded |
| Helpers throw `LogicException` without a dispatcher that can add listeners; with no dispatcher a Model fires nothing | `tests/Persistence/ModelEventRegistrationTest` (`dispatcherRules`) | coded |
| `saveQuietly()` and `withoutEvents()` silence every model and restore the counter after an exception | `tests/Persistence/ModelWithoutEventsTest` | coded |
| Mass `update()` and `delete()` fire no event | `tests/Persistence/ModelEventsTest` (`massUpdateAndMassDeleteFireNothing`) | coded |
| `update()` and `delete()` with no condition of the caller are refused, an empty group and a global scope are none, and `updateAll()` and `deleteAll()` reach every row of the scoped query | `tests/Persistence/WholeTableWriteTest` | coded |
| A throwing listener aborts the save; inside `transaction()` the write rolls back; there is no after-commit dispatch | `tests/Persistence/ModelEventsTransactionTest` | coded |
| `OwnsModelSlot` holds the dispatcher, scopes, listeners and counter; two plugin models do not share them; `resetSlot()` clears the new members | `tests/Persistence/ModelSlotTest` (FW-016; methods `scopesAndListenersStayPerSlot`, `counterIsPerSlot`, `resetSlotClearsEveryMember`, `anOccupiedSlotIsReplacedWithAWarning`) | coded |
| The new static members are on the closed static list | `tests/Architecture/StaticSurfaceListTest` | coded |
| Scopes apply to `get`, `first`, `find`, `count`, `exists`, `paginate`, `chunk`, `update`, `delete`; only `withoutGlobalScope(s)` removes them | `tests/Persistence/GlobalScopeTest` | coded |
| A local scope runs on the receiver, its conditions are grouped, a local `orWhere()` cannot escape, `newQuery()` never applies one | `tests/Persistence/LocalScopeTest` | coded |
| A caller's `orWhere()` cannot escape a scope | `tests/Persistence/GlobalScopeTest` (`scopeConditionsAreGrouped`) | coded |
| `newQuery()` has scopes; `newModelQuery()` and `newQueryWithoutScopes()` do not; `$with` applies to `newQuery()` and `newQueryWithoutScopes()` only, as Laravel's `newQuery()` and `newQueryWithoutScopes()` do (`entryPoints`, `withAppliesToNewQueryAndNewQueryWithoutScopesOnly`) | `tests/Persistence/GlobalScopeTest` | coded |
| `save()` and `delete()` work on a model loaded without scopes and do not apply them | `tests/Persistence/GlobalScopeInstanceTest` | coded |
| `fresh()` and `refresh()` read under the scopes, and a hidden row is `null` or not found | `tests/Persistence/GlobalScopeInstanceTest` (`aRowThatTheScopeHidesIsNotReadAgain`) | coded |
| A model that was read under a scope is not written to a row that the scope now hides, nor to an id that was not read under it; a row that left the scope by its own change is still written while the conditions are the same | `tests/Persistence/GlobalScopeInstanceTest` (`aWriteOfARowThatTheFilterNowHidesIsNotFound`, `anIdThatWasNotReadIsLookedForUnderTheFilter`, `aRowThatItsOwnChangeTookOutOfAScopeIsStillWritten`, `leavingAnotherScopeDoesNotOpenTheRowToAnotherCustomer`) | coded |
| `#[ScopedBy]`, subclass inheritance, scopes in relation and eager-load queries (`aScopeAppliesInRelationAndEagerLoadQueries`) | `tests/Persistence/GlobalScopeDeclarationTest` | coded |
| `CastsAttributes`: signature, call for null and for an absent key, array return over several columns | `tests/Persistence/CastsAttributesTest` | coded |
| `set()` runs at assignment: a read before `save()` sees the stored form, and a multi-column cast reads the columns the assignment wrote | `tests/Persistence/CastsAttributesTest` (`setRunsAtAssignment`) | coded |
| `date`, `immutable_datetime` and `timestamp` casts read and write the stated forms | `tests/Persistence/ModelDateCastsTest` | coded |
| An instant of another zone comes back the same, and a day stays the same day, with the server in three zones, on SQLite, MySQL and PostgreSQL | `tests/Persistence/ModelInstantTest` | coded |
| Built-in casts unchanged | `tests/Persistence/ModelCastingTest` | coded |
| `Collection` from `all()`, `get()`, `chunk()` and the to-many relations; `newCollection()` hook | `tests/Persistence/CollectionTest` | coded |
| Collection parity with Laravel method by method: key preservation, callback arguments, `each()` stop, `contains()`, `find()` and `pluck()` forms | `tests/Persistence/CollectionContractTest` | coded |
| Every public method of `Model`, `ModelQuery`, `Relation` (and its four implementations) and `Collection` has a contract test; the list of methods without one is empty | `tests/Tooling/PersistenceContractCoverageTest` (proofs in `ModelContractTest`, `ModelQueryContractTest`, `RelationContractTest`, `CollectionContractTest`) | coded |
| Serialization of loaded relations (`toArray()` and `json_encode()` agree), `$hidden`, `$visible`, cycle guard | `tests/Persistence/ModelRelationSerializationTest` | coded |
| `jsonResponse()` and an Inertia prop serialize loaded relations as `toArray()` does (the serializer factory registers `CollectionNormalizer`) | `tests/Http/Response/ModelRelationJsonResponseTest` | coded |
| Raw builder returns `list<array>` | `tests/Persistence/Query/QueryBuilderTest` | coded |
| `where(col, null)` is `IS NULL` and `where(col, '<>', null)` is `IS NOT NULL`, as Laravel's query builder; `!=` is an alias of `<>` | `tests/Persistence/Query/QueryBuilderNullComparisonTest` | coded |
| `find()` eager-loads `with()` and `$with`; `Collection::contains()` matches models by key; a relation resolves the same twice | `tests/Persistence/FindCollectionRelationsTest` | coded |
| `getQuery()` of each relation (has many, has one, belongs to, belongs to many) reads its parent's rows only, a parent without its key reads none, and each call is a fresh query | `tests/Persistence/RelationshipsTest` | coded |
| Date casts serialize as strings in `toArray()`, JSON, `jsonResponse()` and Inertia props; `fill()` skips integer keys; `withoutEvents()` never leaves a negative mute counter | `tests/Persistence/ModelSerializationFixesTest`, `tests/Http/Serializer/ModelDateSerializationTest` | coded |
| `save()` writes only the dirty attributes: two copies that change different columns keep both writes, a clean save writes nothing and keeps `updated_at`; `updateOrInsert()` changes one row where the connection claims `Capability::UpdateLimit` | `tests/Persistence/ModelDirtyUpdateTest`, `tests/Persistence/ModelTimestampCastsTest` (`aSaveWithNothingDirtyKeepsTheUpdatedAtColumn`), `tests/Database/Matrix/ModelWriteMatrixTest` | coded |

## Consumer impact

- **All consumers:** a relation's `getQuery()` now reads its parent's rows only. Code that read the whole related table through it (and filtered by hand, or did not) gets the parent's rows; code that needs every row asks the related model's `query()`.
- **middag-io/moodle:**
  - its Moodle connection adapter stays the only code that talks to DML; nothing in the adapter changes for the builder;
  - each plugin declares `PluginModel` with `OwnsModelSlot`, and its kernel sets the connection, the cast container, the Model event dispatcher and the scopes on that class at bootstrap, so two plugins on one site do not share them;
  - code that branches a shared builder calls `clone()`, and a group closure needs no return value; the release notes list the builder's mutability as a change of behaviour, because no signature diff shows it;
  - code that reads the result of `ModelQuery::get()` iterates the collection or calls `all()` on it for a plain array;
  - Moodle code that sends mail or calls an HTTP service after a commit does it after the outer `transaction()` returns, not in a `created` listener. A message to a queue in the same database is dispatched inside the transaction (amendment of 2026-12-22).
- **middag-io/wordpress:**
  - the same rule as Moodle: each plugin declares `PluginModel` with `OwnsModelSlot` and sets the connection resolver, the cast container, the dispatcher and the scopes on it, so plugins in one request do not share them;
  - model event listeners are registered on the concrete model classes and kept in the plugin's slot; a listener for every model of the plugin is a Symfony listener that checks `instanceof PluginModel`;
  - tenant or ownership scopes are declared with `#[ScopedBy]` on the base model;
  - the `$wpdb` adapter is unchanged.
- **Demo:**
  - `domain/` uses `Model` only in its infrastructure layer and reaches it through repositories;
  - it shows a cancelling `saving` listener, a scope declared with `#[ScopedBy]`, a multi-column cast and a loaded relation in an Inertia prop;
  - it runs the same persistence tests against each target's connection.
- **Boilerplates:**
  - both ship `PluginModel` with `OwnsModelSlot`;
  - both ship the architecture rule that no entity extends `Model` and that domain code does not depend on `Model`;
  - neither suggests `illuminate/database`.

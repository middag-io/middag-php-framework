---
title: 'Model: own persistence layer with Laravel Model semantics'
status: accepted
date: 2026-03-29
last-updated: 2026-12-04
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
- By default one transaction writes one aggregate. A transaction that spans aggregates is an exception justified at the call site.
- **Merit rule.** A Laravel Model feature is in the framework when it has a consumer in the product family or protects a guarantee (tenant isolation, cancellable validation), can run on the connection seam, and has a test. Everything else is listed under Deliberate exceptions with a reason. There is no standing list of features to close.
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
- `paginate()`, `count()`, `exists()`, `chunk()`, `lazy()`, `cursor()` and every aggregate leave the caller's builder unchanged. They work on a clone. Laravel clones for its pagination count and aggregates, but its `chunk()` and `lazy()` call `offset()` and `limit()` on the builder itself; the framework deliberately does not (see Deliberate exceptions).
- Identifier validation does not change: every identifier is checked when the method is called, and values are always bound.
- `for(string $table)`, `compile(): array`, `toSql()` and `getBindings()` stay. `toSql()` and `getBindings()` have Laravel's names and meaning. `for()` (a builder with no connection, whose execution terminals throw) and `compile()` (SQL plus positional bindings) are the framework's own extension, kept for inspection, caching and tests.
- The docblock of `QueryBuilderInterface` states that implementations are mutable and that `clone()` branches them. The builder reference page carries the example above.

`ModelQuery` wraps one builder. It gets a `__clone()` that clones the builder, so a cloned `ModelQuery` is independent.

### Model events

Event names are Laravel's: `saving`, `saved`, `creating`, `created`, `updating`, `updated`, `deleting`, `deleted`. Each is an object in `Middag\Framework\Persistence\Event`:

| Class | Cancellable | Fires |
|---|---|---|
| `Saving`, `Creating`, `Updating`, `Deleting` | yes | before the write |
| `Saved`, `Created`, `Updated`, `Deleted` | no | after the write |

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
- delete: `deleting`, write, `deleted`.

A cancelled `-ing` event stops the operation before any SQL, and `save()` or `delete()` returns `false`. `create()`, `firstOrCreate()` and `updateOrCreate()` go through `save()`, so they fire the same events.

**Cancellation.** PSR-14 gives a listener no useful return value, and `StoppableEventInterface` only stops propagation. The `-ing` events therefore carry state: `cancel()` marks the event, and `isPropagationStopped()` returns the mark, so later listeners do not run. A closure in the Laravel style that returns `false` is wrapped by the registration helpers below, and the wrapper calls `cancel()`. A listener registered directly on the dispatcher calls `cancel()` itself. A return value other than `false` is ignored, and the return value of an `-ed` event is always ignored.

**Registration.** The static helpers have Laravel's names and take a callable: `Model::saving()`, `saved()`, `creating()`, `created()`, `updating()`, `updated()`, `deleting()`, `deleted()`. Also `Model::observe(object $observer)` (one method per event name; a method that returns `false` on an `-ing` event cancels it) and `Model::flushEventListeners()`.

- A helper adds a wrapper listener to the dispatcher for the event class, at priority `0`. The wrapper runs the callable only when `$event->model::class === static::class`, as Laravel's `eloquent.creating: Class` names do.
- A listener for every model is an ordinary Symfony listener on the event class: `#[AsEventListener]` on `Creating::class`, or a subscriber. It picks the model through `$event->model`. Order between listeners uses Symfony priorities.
- The helpers need a dispatcher that can add and remove listeners (`Symfony\Component\EventDispatcher\EventDispatcherInterface`). With none, or with a PSR-14 dispatcher that cannot, a helper throws a `LogicException` that names `Model::setEventDispatcher()`. Laravel's helpers silently register nothing, and a lost validation listener is worse than a loud failure.
- `Model` keeps the wrappers it added, per class, so `flushEventListeners()` removes exactly those.

**Transport.** The framework event dispatcher (the Symfony dispatcher that the container registers, with PSR-14 and Symfony Contracts aliases) delivers the events. The Model slot is typed as `Psr\EventDispatcher\EventDispatcherInterface`, and `fireModelEvent()` calls `dispatch($event)`, so the event name is the event class. The kernel sets the slot after the container is compiled and before any module boot callback. With no dispatcher set, a Model fires nothing and works as before.

**Silence.** `Model::withoutEvents(callable $callback): mixed` runs the callback with a counter raised, so no Model of any class fires an event until it returns. The counter drops in a `finally`. `$model->saveQuietly(): bool` is `static::withoutEvents(fn () => $this->save())`. `delete()` has no quiet form, as in Laravel.

**Mass operations.** `ModelQuery::update()`, `ModelQuery::delete()` and the raw builder's terminals fire no event, because no model is loaded. The reference page says so. A caller that needs events loads the models and calls `save()` or `delete()` on each.

**Transactions and after-commit.** Events fire inside the surrounding transaction, and a listener that throws aborts the operation (FW-007: callback exceptions are not swallowed). When the operation runs inside `ConnectionAdapterInterface::transaction()`, the throw rolls it back. Laravel's after-commit dispatch (`ShouldDispatchAfterCommit`, a listener's `$afterCommit`) is absent by design. Moodle's delegated transaction offers a plugin no commit hook, and the connection seam cannot promise one on every host. A `created` listener that sends mail or dispatches a message therefore runs even if the transaction rolls back later. Side effects that must follow a commit are dispatched by the caller after the outer `transaction()` call returns. The compatibility page lists this as an absence.

**Process state.** The dispatcher is process-wide state. It lives in the Model slot of FW-016 (`Persistence/OwnsModelSlot`), which this decision extends with the members it needs: `$globalScopes`, `$listeners` (the wrappers added per class) and `$mutedEvents` (the counter of `withoutEvents()`). `unsetEventDispatcher()` clears the dispatcher and `Model::resetSlot()` clears every member, the new ones included. On Moodle, one kernel per process writes the slot once at bootstrap. On WordPress, each product declares `abstract class ProductModel extends Model { use OwnsModelSlot; }` and sets the dispatcher, scopes and listeners on that class. The slot is then the product's own, and one plugin cannot replace the dispatcher of another. The members are added to the closed list of FW-016 in the same change.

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

- **Where a scope applies.** A scope is applied when a terminal runs, on a clone of the query, so a `ModelQuery` can be inspected and reused. The terminals are `get()`, `first()`, `find()`, `count()`, the aggregates, `exists()`, `value()`, `pluck()`, `paginate()`, `chunk()`, `lazy()`, `cursor()`, `update()`, `delete()`, `toSql()` and `toBuilder()`. This is Laravel's `applyScopes()` and `toBase()`.
- **Isolation of the scope's conditions.** The conditions a scope adds are wrapped in their own group, and the conditions that were there before are grouped too when they contain an `or`. A caller's `orWhere()` cannot escape the scope: `where(a)->orWhere(b)` plus a tenant scope compiles to `(a or b) and tenant = ?`. Laravel does the same in `callScope()`. `QueryBuilder` gets two `@internal` methods for it, `countWheres(): int` and `nestWheresFrom(int $count): void`.
- **Removal.** `ModelQuery::withoutGlobalScope(Scope|string $scope)`, `withoutGlobalScopes(?array $scopes = null)` and `withGlobalScope(string $identifier, Scope|Closure $scope)`. Nothing else turns a scope off.
- **Instance persistence never applies scopes.** `save()`, `delete()`, `performUpdate()`, `fresh()` and `refresh()` use `newModelQuery()` or `newQueryWithoutScopes()` and filter by the primary key. A model that was loaded with `withoutGlobalScopes()` (an administrator reading another tenant's row, say) must be savable, deletable and refreshable. Under a scoped query its `UPDATE` would match zero rows and report success. The insert path goes through a bare builder and has no scope.
- **Scopes reach the relations.** Relation queries and eager-load queries come from the related model's `newQuery()`, so that model's scopes apply.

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
- `set()` runs when the attributes are prepared for an insert or an update. A scalar return becomes the value of `$key`. An array return replaces the entry for `$key` and is merged into the payload with `array_replace`, as Laravel's `normalizeCastClassResponse()` does.
- The built-in casts (`int`, `float`, `bool`, `string`, `datetime`, `array`, `json`, backed enums) keep their fixed path, and null still passes through them.
- Instances are built once per class through the bound container (`Model::setCastResolver()`), or with `new`.

### Collections

`Middag\Framework\Persistence\Collection` is the framework's own ordered, immutable collection. It implements `Countable`, `IteratorAggregate`, `ArrayAccess` (read only) and `JsonSerializable`.

- Methods: `all()`, `count()`, `isEmpty()`, `isNotEmpty()`, `first(?callable $filter = null, mixed $default = null)`, `last()`, `map()`, `filter()`, `each()`, `reduce()`, `pluck()`, `keyBy()`, `groupBy()`, `values()`, `contains()`, `find()`, `modelKeys()`, `load(string ...$relations)`, `toArray()`.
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
| `#[AsEventListener]` on a class or a method, repeatable | Symfony `Attribute/AsEventListener.php` 7.4 and 8.1 `:19-20` |
| `StoppableEventInterface::isPropagationStopped()` | `psr/event-dispatcher` `StoppableEventInterface.php` `:13`, `:25` |
| Mutable builder; `clone()` is `return clone $this` | `Database/Query/Builder.php` `clone()` `:4927`; `toSql()` `:3524`; `getBindings()` `:4705` |
| Group closure: new builder from `forNestedWhere()`, return ignored, empty group adds nothing | `Query/Builder.php` `where()` `:958-959`, `whereNested()` `:2128`, `forNestedWhere()` `:2140`, `addNestedWhereQuery()` `:2152-2154` |
| Raw builder returns `Collection<int, stdClass>` | `Query/Builder.php` `get()` `:3626-3634` |
| Counting for pagination and aggregates on a clone | `Query/Builder.php` `paginate()` `:3691`, `runPaginationCountQuery()` `:3808-3829`, `aggregate()` `:4145-4150`, `cloneWithout()` `:4937` |
| `chunk()` and `lazy()` change the builder (`offset()`/`limit()` on `$this`) | `Concerns/BuildsQueries.php` `chunk()` `:40`, `:58`; `lazy()` `:254`, `:277` |
| Event order in `save()`, `performUpdate()`, `performInsert()`, `finishSave()`, `delete()` | `Eloquent/Model.php` `:1430`/`:1439`, `:1544`/`:1549`, `:1630`/`:1636`, `:1527`/`:1529`, `:1810`/`:1825`, `:1839` |
| `saveQuietly()`, `withoutEvents()` | `Eloquent/Model.php` `:1419`; `Eloquent/Concerns/HasEvents.php` `:447` |
| Registration, `false` halts, silent when no dispatcher | `Concerns/HasEvents.php` `registerModelEvent()` `:189`, `fireModelEvent()` `:205`, `creating()` `:327`, `observe()` `:74`, `flushEventListeners()` `:381` |
| Dispatcher slot | `Concerns/HasEvents.php` `getEventDispatcher()` `:413`, `setEventDispatcher()` `:424`, `unsetEventDispatcher()` `:434` |
| Mass `update()` and `delete()` go to the base builder, no model event | `Eloquent/Builder.php` `update()` `:1327`, `delete()` `:1569` |
| After-commit exists in Laravel | `illuminate/events` `Events/Dispatcher.php` `:301`, `:610`; `Database/Concerns/ManagesTransactions.php` `afterCommit()` `:368` |
| Scope entry points | `Eloquent/Model.php` `newQuery()` `:1922`, `newModelQuery()` `:1932`, `registerGlobalScopes()` `:1955`, `newQueryWithoutScopes()` `:1969` |
| Instance persistence without scopes | `Eloquent/Model.php` `setKeysForSaveQuery()` `:1607`, `performDeleteOnModel()` `:1900`, `fresh()` `:2157`, `refresh()` `:2174` |
| Scopes applied at terminals, on a clone | `Eloquent/Builder.php` `applyScopes()` `:1646`, `toBase()` `:2101`, `get()` `:926` |
| Scope conditions grouped | `Eloquent/Builder.php` `callScope()` `:1686`, `addNewWheresWithinGroup()` `:1729` |
| Scope removal | `Eloquent/Builder.php` `withGlobalScope()` `:202`, `withoutGlobalScope()` `:219`, `withoutGlobalScopes()` `:238` |
| Scope registry and attribute | `Eloquent/Concerns/HasGlobalScopes.php` `resolveGlobalScopeAttributes()` `:32`, `addGlobalScope()` `:63`, `getGlobalScopes()` `:149`; `Eloquent/Scope.php` `apply()` `:17`; `Eloquent/Attributes/ScopedBy.php` `:8` |
| Cast contract | `illuminate/contracts` `Database/Eloquent/CastsAttributes.php` `get()` `:22`, `set()` `:33` |
| Class casts run for null; only primitive types short-circuit | `Eloquent/Concerns/HasAttributes.php` `castAttribute()` `:853-857`, `getClassCastableAttributeValue()` `:925` |
| `set()` result: array merged, scalar keyed by attribute | `Concerns/HasAttributes.php` `setClassCastableAttribute()` `:1278`, `normalizeCastClassResponse()` `:2074` |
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
- **`updating` and `updated` fire on every update.** The Model has no dirty tracking, and `performUpdate()` always writes. Laravel skips both when nothing changed.
- **Events not carried over.** `retrieved` fires once per hydrated row and no consumer needs it. `replicating` has no consumer, and `replicate()` is a plain copy. The soft-delete events (`restoring`, `restored`, `forceDeleting`, `forceDeleted`) need soft delete, which the framework does not ship. `booting` and `booted` need Laravel's boot machinery.
- **No `$dispatchesEvents` map and no `#[ObservedBy]`.** The event classes are already typed. An observer is an object passed to `observe()`, resolved by the product from its container.
- **A listener return value is not a halt, except `false`.** Laravel's `until()` stops at the first non-null response. Here only `cancel()` or `false` on an `-ing` event stops, and only an `-ing` event can be cancelled.
- **Registration helpers fail without a dispatcher.** Laravel ignores the call.
- **No after-commit dispatch** (`ShouldDispatchAfterCommit`, a listener's `$afterCommit`). The reason is the Moodle delegated transaction, above.
- **Scopes apply to subclasses.** Laravel keys the registry by exact class. Inheriting is the safer default for a tenant scope declared on a base model.
- **A scope closure needs a string identifier.** Laravel keys an anonymous closure by `spl_object_id()`, which cannot be removed later.
- **`set()` runs at storage time**, when the attributes are prepared for the write. Laravel runs it at assignment. The model keeps the value as the caller assigned it until then.
- **Casts have no object cache and no `Cast:argument` strings.** Laravel caches a returned object and writes mutations back on save. Here `get()` runs on every read, and changing the returned object does not change the model. No `CastsInboundAttributes`, `Castable` or comparison contracts.
- **The `Collection` is immutable and a subset.** Laravel's collection is mutable and has a much larger method set. The list above is closed by the merit rule.
- **Relation keys in `toArray()` are the relation name as written.** Laravel snake-cases them by default.
- **`chunk()`, `lazy()` and `cursor()` do not change the builder.** Laravel's `chunk()` and `lazy()` set offset and limit on the receiver. Here they page on a clone, so a caller can keep using the builder after the terminal.
- **`union()` stores a clone.** Laravel keeps a reference to the argument.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Persistence code uses only the connection seam: no PDO, DBAL or `illuminate/*` under `src/Persistence/` | `tests/Architecture/PersistenceUsesConnectionSeamTest` | planned |
| Repository and mapper path | `tests/Persistence/Repository/AbstractRepositoryTest` | coded |
| No entity or domain class extends `Model` | `tests/Architecture/NoEntityExtendsModelTest` | planned |
| `composer.json` has no `illuminate/database` suggestion | `tests/Tooling/ComposerSuggestTest` | planned |
| Builder is mutable; `clone()` branches; nested builders and `union()` arguments are independent | `tests/Persistence/Query/QueryBuilderMutabilityTest` | planned |
| `paginate`, `count`, `exists`, `chunk`, `lazy`, `cursor` and aggregates leave the caller's builder unchanged | `tests/Persistence/Query/QueryBuilderMutabilityTest` (`terminalsLeaveTheBuilderUntouched`) | planned |
| Group closure: new builder, return ignored, empty group adds nothing | `tests/Persistence/Query/QueryBuilderGroupTest` | planned |
| `for()`, `compile()`, `toSql()`, `getBindings()`; execution terminals throw without a connection | `tests/Persistence/Query/QueryBuilderTest` (`testGetBindings`, `testOffModeTerminalsThrow`) | coded |
| Identifier validation unchanged | `tests/Persistence/Query/QueryBuilderIdentifierTest` | coded |
| Event order for insert, update and delete; `create()`, `firstOrCreate()` and `updateOrCreate()` fire them | `tests/Persistence/ModelEventsTest` | planned |
| `-ing` events cancel through `cancel()` and through a closure returning `false`; the write does not run; later listeners do not run | `tests/Persistence/ModelEventsTest` (`cancellation`) | planned |
| Per-class helpers fire for the exact class only; an `#[AsEventListener]` on the event class hears every model; priorities order them | `tests/Persistence/ModelEventRegistrationTest` | planned |
| Helpers throw `LogicException` without a dispatcher that can add listeners; with no dispatcher a Model fires nothing | `tests/Persistence/ModelEventRegistrationTest` (`dispatcherRules`) | planned |
| `saveQuietly()` and `withoutEvents()` silence every model and restore the counter after an exception | `tests/Persistence/ModelWithoutEventsTest` | planned |
| Mass `update()` and `delete()` fire no event | `tests/Persistence/ModelEventsTest` (`massOperations`) | planned |
| A throwing listener aborts the save; inside `transaction()` the write rolls back; there is no after-commit dispatch | `tests/Persistence/ModelEventsTransactionTest` | planned |
| `OwnsModelSlot` holds the dispatcher, scopes, listeners and counter; two product models do not share them; `resetSlot()` clears the new members | `tests/Persistence/ModelSlotTest` (FW-016; methods `scopesAndListenersStayPerSlot`, `counterIsPerSlot`, `resetSlotClearsEveryMember`) | planned |
| The new static members are on the closed static list | `tests/Architecture/StaticSurfaceListTest` | planned |
| Scopes apply to `get`, `first`, `find`, `count`, `exists`, `paginate`, `chunk`, `update`, `delete`; only `withoutGlobalScope(s)` removes them | `tests/Persistence/GlobalScopeTest` | planned |
| A caller's `orWhere()` cannot escape a scope | `tests/Persistence/GlobalScopeTest` (`scopeConditionsAreGrouped`) | planned |
| `newQuery()` has scopes; `newModelQuery()` and `newQueryWithoutScopes()` do not; `$with` applies to the first two only | `tests/Persistence/GlobalScopeTest` (`entryPoints`) | planned |
| `save()`, `delete()`, `fresh()` and `refresh()` work on a model loaded without scopes and never apply them | `tests/Persistence/GlobalScopeInstanceTest` | planned |
| `#[ScopedBy]`, subclass inheritance, scopes in relation and eager-load queries | `tests/Persistence/GlobalScopeDeclarationTest` | planned |
| `CastsAttributes`: signature, call for null and for an absent key, array return over several columns | `tests/Persistence/ModelCastsAttributesTest` | planned |
| Built-in casts unchanged | `tests/Persistence/ModelCastingTest` | coded |
| `Collection` from `all()`, `get()`, `chunk()` and the to-many relations; `newCollection()` hook | `tests/Persistence/CollectionTest` | planned |
| Serialization of loaded relations, `$hidden`, cycle guard | `tests/Persistence/ModelSerializationTest` | planned |
| Raw builder returns `list<array>` | `tests/Persistence/Query/QueryBuilderTest` | coded |

## Consumer impact

- **middag-io/moodle:**
  - its Moodle connection adapter stays the only code that talks to DML; nothing in the adapter changes for the builder;
  - the kernel sets the Model event dispatcher once at bootstrap, in the default slot;
  - code that branches a shared builder calls `clone()`, and a group closure needs no return value; the release notes list the builder's mutability as a change of behaviour, because no signature diff shows it;
  - code that reads the result of `ModelQuery::get()` iterates the collection or calls `all()` on it for a plain array;
  - Moodle code that needs an effect after commit does it after the outer `transaction()` returns, not in a `created` listener.
- **middag-io/wordpress:**
  - each product declares `ProductModel` with `OwnsModelSlot` and sets the connection resolver, the cast container, the dispatcher, scopes and listeners on it, so plugins in one request do not share them;
  - tenant or ownership scopes are declared with `#[ScopedBy]` on the base model;
  - the `$wpdb` adapter is unchanged.
- **Demo:**
  - `domain/` uses `Model` only in its infrastructure layer and reaches it through repositories;
  - it shows a cancelling `saving` listener, a scope declared with `#[ScopedBy]`, a multi-column cast and a loaded relation in an Inertia prop;
  - it runs the same persistence tests against each target's connection.
- **Boilerplates:**
  - both ship `ProductModel` (WordPress with `OwnsModelSlot`, Moodle with the default slot);
  - both ship the architecture rule that no entity extends `Model` and that domain code does not depend on `Model`;
  - neither suggests `illuminate/database`.

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Persistence\Contract\CastsAttributes;
use Middag\Framework\Persistence\Contract\ConnectionResolverInterface;
use Middag\Framework\Persistence\Event\CancellableModelEvent;
use Middag\Framework\Persistence\Event\Created;
use Middag\Framework\Persistence\Event\Creating;
use Middag\Framework\Persistence\Event\Deleted;
use Middag\Framework\Persistence\Event\Deleting;
use Middag\Framework\Persistence\Event\ModelEvent;
use Middag\Framework\Persistence\Event\Retrieved;
use Middag\Framework\Persistence\Event\Saved;
use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Event\Updated;
use Middag\Framework\Persistence\Event\Updating;
use Middag\Framework\Persistence\Internal\ExactNumber;
use Middag\Framework\Persistence\Internal\ReadFilter;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Persistence\Relation\BelongsTo;
use Middag\Framework\Persistence\Relation\BelongsToMany;
use Middag\Framework\Persistence\Relation\HasMany;
use Middag\Framework\Persistence\Relation\HasOne;
use Middag\Framework\Persistence\Relation\Relation;
use Middag\Framework\Persistence\Scope\Scope;
use Middag\Framework\Persistence\Scope\ScopedBy;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionObject;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ListenerDispatcher;
use Throwable;
use UnitEnum;

/**
 * Vanilla Eloquent-like Active Record base (OSS).
 *
 * A thin, host-agnostic ActiveRecord built on the {@see QueryBuilder} (reads)
 * and the {@see ConnectionAdapterInterface} record helpers (writes). It ships plain
 * attribute fill/cast, fluent finders (find/all/where/first), and a save()
 * that routes to performInsert()/performUpdate().
 *
 * Mass assignment is closed by default, as in Eloquent: $guarded is ['*'],
 * so declare $fillable for the keys fill()/create() may set. $hidden keeps
 * attributes out of toArray()/jsonSerialize() and so out of JSON and Inertia
 * props.
 *
 * Events follow Laravel's `Eloquent\Concerns\HasEvents` (FW-013): save() and
 * delete() own the event sequence and the protected
 * performInsert()/performUpdate() seams stay free for a subclass. Global scopes
 * follow `HasGlobalScopes`: newQuery() applies them. A model that was read under
 * them is written by its id only while they still reach its row; see save().
 *
 * @api
 */
abstract class Model implements JsonSerializable
{
    // The seven static members (connection, cast container, cast cache,
    // dispatcher, global scopes, listeners, mute counter): see the trait.
    use OwnsModelSlot;

    /** The event class of each event name, in Laravel's order. */
    private const array EVENT_CLASSES = [
        'retrieved' => Retrieved::class,
        'saving' => Saving::class,
        'saved' => Saved::class,
        'creating' => Creating::class,
        'created' => Created::class,
        'updating' => Updating::class,
        'updated' => Updated::class,
        'deleting' => Deleting::class,
        'deleted' => Deleted::class,
    ];

    protected string $table = '';

    protected string $primaryKey = 'id';

    /**
     * Relations eager-loaded by newQuery() and newQueryWithoutScopes(), as
     * Laravel's `$with`.
     *
     * @var list<string>
     */
    protected array $with = [];

    protected bool $incrementing = true;

    /**
     * Auto-manage created_at/updated_at on save. Opt-in: Eloquent defaults
     * true, but the OSS base defaults false so vanilla tables without the
     * columns keep working. Set true on models whose table has both columns.
     */
    protected bool $timestamps = false;

    protected ?string $connectionName = null;

    /**
     * Attributes open to mass assignment (the constructor, fill(), create(),
     * firstOrNew(), firstOrCreate(), updateOrCreate()). When declared it wins:
     * a listed key is assigned even under the default $guarded.
     *
     * @var list<string>
     */
    protected array $fillable = [];

    /**
     * Attributes closed to mass assignment. The default ['*'] closes every
     * attribute that $fillable does not list, so mass assignment on a model
     * that declares neither throws a LogicException, as in Eloquent. Set it to a list of keys to
     * block only those (matched case-insensitively), or to [] to open every
     * key; even then a key with a dot or a leading underscore is skipped, and
     * a key that is not a bare column name is rejected when the record is
     * inserted, before it reaches the connection.
     *
     * @var list<string>
     */
    protected array $guarded = ['*'];

    /**
     * Attributes left out of toArray() and jsonSerialize(), and so out of
     * JSON and Inertia props. They stay readable through getAttribute() and
     * are still persisted.
     *
     * @var list<string>
     */
    protected array $hidden = [];

    /**
     * When not empty, the only attributes and loaded relations toArray() and
     * jsonSerialize() keep (an allowlist; $hidden is applied to what is left).
     *
     * @var list<string>
     */
    protected array $visible = [];

    /** @var array<string, string> */
    protected array $casts = [];

    /** @var array<string, mixed> */
    protected array $attributes = [];

    /**
     * The attributes as last read from or written to the database: the base
     * of {@see self::getDirty()}, as Laravel's `$original`.
     *
     * @var array<string, mixed>
     */
    protected array $original = [];

    /** @var array<string, mixed> */
    protected array $relations = [];

    protected bool $exists = false;

    /** @var array<string, mixed> what the row has to hold still in the write that is under way */
    private array $heldByRow = [];

    /** The global scopes this record was read under; null when it was read with none, or not read. */
    private ?ReadFilter $readFilter = null;

    /** True while toArray() walks the loaded relations of this instance (cycle guard). */
    private bool $serializing = false;

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->attributes)) {
            return $this->getAttribute($name);
        }

        if (array_key_exists($name, $this->relations)) {
            return $this->relations[$name];
        }

        if ($this->isRelationMethod($name)) {
            $relation = $this->{$name}();

            if ($relation instanceof Relation) {
                return $this->relations[$name] = $relation->getResults();
            }
        }

        return $this->getAttribute($name);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    public function __isset(string $name): bool
    {
        if (array_key_exists($name, $this->attributes)) {
            return true;
        }

        // A cast over several columns has no column of its own.
        return $this->customCast($name) instanceof CastsAttributes && $this->getAttribute($name) !== null;
    }

    /**
     * Forward undefined static calls to a fresh query — this is what lets a
     * local scope `scopeActive()` be invoked as Widget::active().
     *
     * @param array<int, mixed> $parameters
     */
    public static function __callStatic(string $method, array $parameters): mixed
    {
        return static::query()->{$method}(...$parameters); // @phpstan-ignore-line — dynamic local-scope dispatch resolved by ModelQuery::__call
    }

    // ========================================================================
    // CONNECTION RESOLUTION
    // ========================================================================

    /**
     * Set (or clear, with null) the connection resolver of this slot.
     *
     * A slot that already holds another resolver gets the new one and a
     * warning, never an exception (FW-016): two plugins sharing a slot is
     * usually one that did not declare its own `PluginModel`.
     */
    public static function setConnectionResolver(?ConnectionResolverInterface $resolver): void
    {
        if ($resolver instanceof ConnectionResolverInterface && static::$resolver instanceof ConnectionResolverInterface && static::$resolver !== $resolver) {
            self::warnSlotReplaced('connection resolver');
        }

        static::$resolver = $resolver;
    }

    public static function setConnection(ConnectionAdapterInterface $connection): void
    {
        $current = static::$resolver;

        // The same connection again keeps the slot as it is, with no warning.
        if ($current instanceof SingleConnectionResolver && $current->connection() === $connection) {
            return;
        }

        static::setConnectionResolver(new SingleConnectionResolver($connection));
    }

    public static function getConnectionResolver(): ?ConnectionResolverInterface
    {
        return static::$resolver;
    }

    /**
     * Bind (or clear) the PSR container used to instantiate custom cast classes.
     *
     * With a container set, a {@see CastsAttributes} may declare constructor
     * dependencies and they are autowired; without one, casts are built with
     * `new` and must be zero-arg constructible. Changing the resolver clears
     * the instance cache so already-built casts are not reused across it. A
     * slot that already holds another container is replaced with a warning.
     */
    public static function setCastResolver(?ContainerInterface $container): void
    {
        if ($container instanceof ContainerInterface && static::$castResolver instanceof ContainerInterface && static::$castResolver !== $container) {
            self::warnSlotReplaced('cast container');
        }

        static::$castResolver = $container;
        static::$castInstances = [];
    }

    /**
     * The Model event dispatcher of this slot, as Laravel's
     * `HasEvents::getEventDispatcher()`.
     */
    public static function getEventDispatcher(): ?EventDispatcherInterface
    {
        return static::$dispatcher;
    }

    /**
     * Set the Model event dispatcher of this slot, as Laravel's
     * `HasEvents::setEventDispatcher()`. A slot that already holds another
     * dispatcher is replaced with a warning, never an exception (FW-016).
     */
    public static function setEventDispatcher(EventDispatcherInterface $dispatcher): void
    {
        if (static::$dispatcher instanceof EventDispatcherInterface && static::$dispatcher !== $dispatcher) {
            self::warnSlotReplaced('event dispatcher');
        }

        static::$dispatcher = $dispatcher;
    }

    /**
     * Remove the dispatcher of this slot: a Model then fires no event.
     */
    public static function unsetEventDispatcher(): void
    {
        static::$dispatcher = null;
    }

    /**
     * Clear every member of this slot: connection, cast container, cast cache,
     * dispatcher, global scopes, listeners and the mute counter.
     */
    public static function resetSlot(): void
    {
        static::$resolver = null;
        static::$castResolver = null;
        static::$castInstances = [];
        static::$dispatcher = null;
        static::$globalScopes = [];
        static::$listeners = [];
        static::$mutedEvents = 0;
    }

    public function resolveConnection(): ConnectionAdapterInterface
    {
        if (!static::$resolver instanceof ConnectionResolverInterface) {
            throw new LogicException(
                'No connection resolver set. Call Model::setConnection() or Model::setConnectionResolver() first.'
            );
        }

        return static::$resolver->connection($this->connectionName);
    }

    // ========================================================================
    // EVENTS (Illuminate\Database\Eloquent\Concerns\HasEvents)
    // ========================================================================

    /**
     * Register a `retrieved` listener for this exact class, as Laravel's
     * `HasEvents::retrieved()`.
     */
    public static function retrieved(callable $callback): void
    {
        static::registerModelEvent(Retrieved::class, $callback);
    }

    /**
     * Register a `saving` listener for this exact class; a closure returning
     * `false` cancels the save, as Laravel's `HasEvents::saving()`.
     */
    public static function saving(callable $callback): void
    {
        static::registerModelEvent(Saving::class, $callback);
    }

    public static function saved(callable $callback): void
    {
        static::registerModelEvent(Saved::class, $callback);
    }

    public static function creating(callable $callback): void
    {
        static::registerModelEvent(Creating::class, $callback);
    }

    public static function created(callable $callback): void
    {
        static::registerModelEvent(Created::class, $callback);
    }

    public static function updating(callable $callback): void
    {
        static::registerModelEvent(Updating::class, $callback);
    }

    public static function updated(callable $callback): void
    {
        static::registerModelEvent(Updated::class, $callback);
    }

    public static function deleting(callable $callback): void
    {
        static::registerModelEvent(Deleting::class, $callback);
    }

    public static function deleted(callable $callback): void
    {
        static::registerModelEvent(Deleted::class, $callback);
    }

    /**
     * Register an observer: one method per event name (`creating`, `saved`...).
     * A method that returns `false` on an `-ing` event cancels it, as
     * Laravel's `HasEvents::observe()`.
     */
    public static function observe(object $observer): void
    {
        foreach (self::EVENT_CLASSES as $name => $eventClass) {
            if (method_exists($observer, $name)) {
                /** @var callable $callback the observer method method_exists() just found */
                $callback = [$observer, $name];

                static::registerModelEvent($eventClass, $callback);
            }
        }
    }

    /**
     * Remove exactly the wrappers the registration helpers added for this
     * class, as Laravel's `HasEvents::flushEventListeners()`.
     */
    public static function flushEventListeners(): void
    {
        $dispatcher = static::$dispatcher;

        foreach (static::$listeners[static::class] ?? [] as [$eventClass, $wrapper]) {
            if ($dispatcher instanceof ListenerDispatcher) {
                $dispatcher->removeListener($eventClass, $wrapper);
            }
        }

        unset(static::$listeners[static::class]);
    }

    /**
     * Run a callback with every Model event of this slot silent, as Laravel's
     * `HasEvents::withoutEvents()`. The counter drops in a `finally`.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     *
     * @return TReturn
     */
    public static function withoutEvents(callable $callback): mixed
    {
        ++static::$mutedEvents;

        try {
            return $callback();
        } finally {
            // resetSlot() inside the callback zeroes the counter; never go below it.
            static::$mutedEvents = max(0, static::$mutedEvents - 1);
        }
    }

    /**
     * Whether a `retrieved` listener may exist; asked once per query by
     * ModelQuery so a model without one costs nothing per row.
     *
     * @internal
     */
    public function isListeningForRetrieved(): bool
    {
        $dispatcher = static::$dispatcher;

        if (static::$mutedEvents > 0 || !$dispatcher instanceof EventDispatcherInterface) {
            return false;
        }

        // A PSR-14 dispatcher cannot say; fire and let it route.
        return !$dispatcher instanceof ListenerDispatcher || $dispatcher->hasListeners(Retrieved::class);
    }

    /**
     * @internal
     */
    public function fireRetrieved(): void
    {
        $this->fireModelEvent(new Retrieved($this));
    }

    /**
     * @internal used by ModelQuery to say which global scopes the row was read under
     */
    public function readUnder(ReadFilter $filter): void
    {
        $this->readFilter = $filter;
    }

    // ========================================================================
    // GLOBAL SCOPES (Illuminate\Database\Eloquent\Concerns\HasGlobalScopes)
    // ========================================================================

    /**
     * Register a global scope on this class, as Laravel's `addGlobalScope()`: a
     * Scope is keyed by its class, a closure needs a string identifier. It
     * applies to subclasses too. Returns the registered scope.
     */
    public static function addGlobalScope(Closure|Scope|string $scopeOrIdentifier, Closure|Scope|null $implementation = null): Closure|Scope
    {
        if (is_string($scopeOrIdentifier) && $implementation !== null) {
            return static::$globalScopes[static::class][$scopeOrIdentifier] = $implementation;
        }

        if ($scopeOrIdentifier instanceof Scope) {
            return static::$globalScopes[static::class][$scopeOrIdentifier::class] = $scopeOrIdentifier;
        }

        throw new InvalidArgumentException('Global scope must be an instance of Scope, or an identifier with a Closure or Scope implementation.');
    }

    /**
     * The global scopes of this class, by identifier: the `#[ScopedBy]`
     * declarations and the registered ones, parents first.
     *
     * @return array<string, Closure|Scope>
     */
    public static function getGlobalScopes(): array
    {
        $classes = array_reverse(array_values(class_parents(static::class) ?: []));
        $classes[] = static::class;

        $scopes = [];

        foreach ($classes as $class) {
            foreach ((new ReflectionClass($class))->getAttributes(ScopedBy::class) as $attribute) {
                foreach ($attribute->newInstance()->classes as $scopeClass) {
                    $scopes[$scopeClass] = new $scopeClass();
                }
            }

            foreach (static::$globalScopes[$class] ?? [] as $identifier => $scope) {
                $scopes[$identifier] = $scope;
            }
        }

        return $scopes;
    }

    // ========================================================================
    // QUERY ENTRY POINTS
    // ========================================================================

    /**
     * A query with the global scopes applied and `$with` eager-loaded (the
     * entry point of `query()`, `find()`, `all()`, `where()` and the relation
     * queries), as Laravel's `newQuery()`.
     *
     * @return ModelQuery<static>
     */
    public function newQuery(): ModelQuery
    {
        $query = $this->newQueryWithoutScopes();

        foreach (static::getGlobalScopes() as $identifier => $scope) {
            $query->withGlobalScope($identifier, $scope);
        }

        return $query;
    }

    /**
     * A bare query: no global scope and no `$with`.
     *
     * @return ModelQuery<static>
     */
    public function newModelQuery(): ModelQuery
    {
        return new ModelQuery(QueryBuilder::on($this->resolveConnection(), $this->getTable()), $this); // @phpstan-ignore-line — $this IS static at runtime; phpstan invariance limitation
    }

    /**
     * A query with `$with` eager-loaded and no global scope.
     *
     * @return ModelQuery<static>
     */
    public function newQueryWithoutScopes(): ModelQuery
    {
        $query = $this->newModelQuery();

        if ($this->with !== []) {
            $query->with(...$this->with);
        }

        return $query;
    }

    /**
     * @return ModelQuery<static>
     */
    public static function query(): ModelQuery
    {
        return (new static())->newQuery(); // @phpstan-ignore-line — called on a concrete subclass
    }

    /**
     * @return ModelQuery<static>
     */
    public static function onConnection(ConnectionAdapterInterface $connection): ModelQuery
    {
        $model = new static(); // @phpstan-ignore-line — called on a concrete subclass
        $query = new ModelQuery(QueryBuilder::on($connection, $model->getTable()), $model);

        if ($model->with !== []) {
            $query->with(...$model->with);
        }

        foreach (static::getGlobalScopes() as $identifier => $scope) {
            $query->withGlobalScope($identifier, $scope);
        }

        return $query;
    }

    public static function find(mixed $id): ?static
    {
        return static::query()->find($id);
    }

    public static function findOrFail(mixed $id): static
    {
        $model = static::find($id);

        if ($model === null) {
            throw self::notFound();
        }

        return $model;
    }

    /**
     * @return Collection<int, static>
     */
    public static function all(): Collection
    {
        return static::query()->get();
    }

    /**
     * The collection hook (Laravel `HasCollection::newCollection()`): override
     * it to return a {@see Collection} subclass for this model.
     *
     * @param array<int, static> $models
     *
     * @return Collection<int, static>
     */
    public function newCollection(array $models = []): Collection
    {
        return new Collection($models);
    }

    public static function first(): ?static
    {
        return static::query()->first();
    }

    /**
     * @return ModelQuery<static>
     */
    public static function where(Closure|Expression|string $column, mixed $operator = null, mixed $value = null): ModelQuery
    {
        return match (func_num_args()) {
            1 => static::query()->where($column),
            2 => static::query()->where($column, $operator),
            default => static::query()->where($column, $operator, $value),
        };
    }

    // ========================================================================
    // CREATORS
    // ========================================================================

    /**
     * Mass-assign $attributes and persist a new record.
     *
     * @param array<string, mixed> $attributes
     */
    public static function create(array $attributes): static
    {
        $model = new static($attributes); // @phpstan-ignore-line — concrete subclass at runtime
        $model->save();

        return $model;
    }

    /**
     * First record matching $attributes, or a NEW (unsaved) instance filled
     * with $attributes + $values.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function firstOrNew(array $attributes, array $values = []): static
    {
        $existing = static::queryWhereAll($attributes)->first();

        if ($existing instanceof Model) {
            return $existing;
        }

        return new static(array_merge($attributes, $values)); // @phpstan-ignore-line — concrete subclass at runtime
    }

    /**
     * First record matching $attributes, or one created from $attributes + $values.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function firstOrCreate(array $attributes, array $values = []): static
    {
        $existing = static::queryWhereAll($attributes)->first();

        if ($existing instanceof Model) {
            return $existing;
        }

        return static::create(array_merge($attributes, $values));
    }

    /**
     * Update the first record matching $attributes with $values, or create one
     * from $attributes + $values.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $existing = static::queryWhereAll($attributes)->first();

        if ($existing instanceof Model) {
            $existing->fill($values)->save();

            return $existing;
        }

        return static::create(array_merge($attributes, $values));
    }

    /**
     * Eager-load the given relations onto this already-loaded instance.
     */
    public function load(string ...$relations): static
    {
        if ($relations !== []) {
            static::query()->with(...$relations)->eagerLoadRelations([$this]);
        }

        return $this;
    }

    public function setRelation(string $relation, mixed $value): static
    {
        $this->relations[$relation] = $value;

        return $this;
    }

    public function getRelation(string $relation): mixed
    {
        return $this->relations[$relation] ?? null;
    }

    public function relationLoaded(string $relation): bool
    {
        return array_key_exists($relation, $this->relations);
    }

    // ========================================================================
    // ATTRIBUTES
    // ========================================================================

    /**
     * @param array<array-key, mixed> $attributes
     */
    public function fill(array $attributes): static
    {
        $totallyGuarded = $this->fillable === [] && $this->guarded === ['*'];

        foreach ($attributes as $key => $value) {
            // An integer key (a list payload) can never be a fillable attribute
            // name; Eloquent's fill() only ever asks about string keys.
            if (!is_string($key)) {
                continue;
            }

            if ($this->isFillable($key)) {
                $this->setAttribute($key, $value);
            } elseif ($totallyGuarded) {
                throw new LogicException(sprintf(
                    'Add [%s] to the $fillable property to allow mass assignment on [%s].',
                    $key,
                    static::class,
                ));
            }
        }

        return $this;
    }

    /**
     * Whether mass assignment may set $key (Eloquent's rules).
     *
     * A key listed in $fillable is fillable. Otherwise a guarded key is not
     * (see {@see isGuarded()}). Otherwise the key is fillable only when
     * $fillable is empty and the key has no dot and no leading underscore.
     * With the default $guarded = ['*'] and no $fillable, nothing is.
     */
    public function isFillable(string $key): bool
    {
        if (in_array($key, $this->fillable, true)) {
            return true;
        }

        if ($this->isGuarded($key)) {
            return false;
        }

        return $this->fillable === [] && !str_contains($key, '.') && !str_starts_with($key, '_');
    }

    /**
     * Whether $guarded blocks $key: always under ['*'], otherwise when the
     * key is listed, compared case-insensitively.
     */
    public function isGuarded(string $key): bool
    {
        if ($this->guarded === []) {
            return false;
        }

        if ($this->guarded === ['*']) {
            return true;
        }

        foreach ($this->guarded as $guarded) {
            if (strcasecmp($guarded, $key) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The attributes toArray() and jsonSerialize() leave out.
     *
     * @return list<string>
     */
    public function getHidden(): array
    {
        return $this->hidden;
    }

    /**
     * The allowlist of toArray() and jsonSerialize(); empty means no allowlist.
     *
     * @return list<string>
     */
    public function getVisible(): array
    {
        return $this->visible;
    }

    /**
     * Assign an attribute. A custom cast ({@see CastsAttributes}) runs here: a
     * scalar it returns becomes the value of $key, an array is merged into the
     * attributes (Laravel `setClassCastableAttribute()`), so a read before
     * save() sees the stored form. Built-in casts apply on read and on save.
     */
    public function setAttribute(string $key, mixed $value): static
    {
        $custom = $this->customCast($key);

        if ($custom instanceof CastsAttributes) {
            $result = $custom->set($this, $key, $value, $this->attributes);
            $this->attributes = array_replace($this->attributes, is_array($result) ? $result : [$key => $result]);

            return $this;
        }

        $this->attributes[$key] = $value;

        return $this;
    }

    /**
     * Read an attribute, applying any cast from $casts lazily.
     *
     * Missing keys return null, except under a custom cast, which is called
     * with null (it may build its value from other columns). Recognised cast
     * tokens: int|integer, float|double|real, decimal:N (an exact number, as text with
     * N decimal places), bool|boolean, string, array|json,
     * datetime|immutable_datetime (DateTimeImmutable; kept in UTC, and a text
     * that names no zone is in UTC), date (DateTimeImmutable at 00:00:00 in UTC),
     * timestamp (int Unix seconds) and a backed enum class; unknown tokens pass
     * the value through unchanged.
     */
    public function getAttribute(string $key): mixed
    {
        $custom = $this->customCast($key);

        if ($custom instanceof CastsAttributes) {
            return $custom->get($this, $key, $this->attributes[$key] ?? null, $this->attributes);
        }

        if (!array_key_exists($key, $this->attributes)) {
            return null;
        }

        return $this->castAttribute($key, $this->attributes[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getKey(): mixed
    {
        return $this->attributes[$this->primaryKey] ?? null;
    }

    public function getKeyName(): string
    {
        return $this->primaryKey;
    }

    public function getTable(): string
    {
        if ($this->table === '') {
            throw new LogicException(sprintf('Model %s must define a non-empty $table.', static::class));
        }

        return $this->table;
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    /**
     * The attributes changed since the model was read or last saved, with
     * their current values. A value is unchanged when its stored form equals
     * the original's (`5` and `'5'` are equal), as Laravel's `getDirty()`.
     *
     * @return array<string, mixed>
     */
    public function getDirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->original) || !$this->originalIsEquivalent($key, $value)) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Whether any attribute, or the given one, changed since the model was
     * read or last saved.
     */
    public function isDirty(?string $key = null): bool
    {
        $dirty = $this->getDirty();

        return null === $key ? [] !== $dirty : array_key_exists($key, $dirty);
    }

    /**
     * The original value of `$key`, or every original attribute with no key.
     */
    public function getOriginal(?string $key = null): mixed
    {
        return null === $key ? $this->original : ($this->original[$key] ?? null);
    }

    /**
     * Make the current attributes the original ones.
     */
    public function syncOriginal(): static
    {
        $this->original = self::detached($this->attributes);

        return $this;
    }

    // ========================================================================
    // HYDRATION
    // ========================================================================
    /**
     * Build a model instance from a raw persistence row (no events, no casts on
     * write — attributes are stored verbatim and cast lazily on read).
     *
     * @param array<string, mixed> $attributes
     */
    public function newFromBuilder(array $attributes): static
    {
        $model = new static(); // @phpstan-ignore-line — runtime class of $this is concrete
        $model->attributes = $attributes;
        $model->original = self::detached($attributes);
        $model->exists = true;

        return $model;
    }

    // ========================================================================
    // PERSISTENCE: save() and delete() own the event sequence (FW-013); the
    // performInsert()/performUpdate() seams stay overridable
    // ========================================================================

    /**
     * Insert or update. Order, as Laravel's `save()`/`finishSave()` but owned
     * here so an override of the seams keeps its events: `saving`, then
     * `creating` or `updating`, the write, `created` or `updated`, `saved`. A
     * cancelled `-ing` event stops before any SQL and returns false.
     *
     * A record that was read under a global scope is written under it too. When
     * the scope now gives another condition, such as the one of another
     * customer, or the id is not the one that was read, the row is looked for
     * under the scopes first, and a row that they hide is not found. While they
     * give the same conditions, a row that its own change took out of a scope,
     * such as a post that is no longer published, is still saved; one that somebody
     * else changed in a column that a scope compares by value is not. This holds
     * for a record that was created or serialized too. A record that was read with
     * `withoutGlobalScopes()` is saved with none.
     *
     * @throws MiddagNotFoundException when a global scope hides the row, or when it is not there any more
     */
    public function save(): bool
    {
        if (!$this->fireModelEvent(new Saving($this))) {
            return false;
        }

        if ($this->exists) {
            if (!$this->fireModelEvent(new Updating($this))) {
                return false;
            }

            $this->heldByRow = $this->assertReachable();
            $saved = $this->performUpdate();

            if ($saved) {
                $this->fireModelEvent(new Updated($this));
            }
        } else {
            if (!$this->fireModelEvent(new Creating($this))) {
                return false;
            }

            $saved = $this->performInsert();

            if ($saved) {
                $this->readFilter = ReadFilter::created($this);
                $this->fireModelEvent(new Created($this));
            }
        }

        if ($saved) {
            $this->fireModelEvent(new Saved($this));
        }

        return $saved;
    }

    /**
     * Save with every Model event silent, as Laravel's `saveQuietly()`.
     */
    public function saveQuietly(): bool
    {
        return static::withoutEvents(fn (): bool => $this->save());
    }

    /**
     * Delete by primary key: `deleting`, the write, `deleted`. There is no
     * quiet form, as in Laravel. The global scopes hold as in {@see self::save()}.
     *
     * True only when this call removed the row. When somebody removed it first,
     * the answer is false and `deleted` does not fire, unlike Laravel: a
     * listener writes history, and this call deleted nothing.
     *
     * @throws MiddagNotFoundException when a global scope hides the row
     */
    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        if (!$this->fireModelEvent(new Deleting($this))) {
            return false;
        }

        $this->heldByRow = $this->assertReachable();
        $key = $this->requireKey();
        $removed = $this->queryOfTheRow($key)->delete();

        // Nothing removed: gone already, or somebody else's by now.
        if (0 === $removed && [] !== $this->heldByRow && ReadFilter::takenAway($this, $key, $this->heldByRow, true)) {
            throw self::notFound();
        }

        $this->exists = false;

        if ($removed === 0) {
            return false;
        }

        $this->fireModelEvent(new Deleted($this));

        return true;
    }

    /**
     * Re-read this record from the database into a NEW instance, or null when
     * it no longer exists (or was never persisted). The global scopes apply, as
     * in a list: a row that they hide is null too. With no scope, the way is
     * `withoutGlobalScopes()->find($key)`.
     */
    public function fresh(): ?static
    {
        $key = $this->getKey();

        if (!$this->exists || $key === null) {
            return null;
        }

        return $this->newQuery()->find($key);
    }

    /**
     * Reload this instance's attributes from the database in place. The global
     * scopes apply, as in {@see self::fresh()}.
     *
     * @throws MiddagNotFoundException when the row is gone, or a global scope hides it
     */
    public function refresh(): static
    {
        if (!$this->exists) {
            return $this;
        }

        $fresh = $this->newQuery()->find($this->requireKey());

        if (!$fresh instanceof Model) {
            throw self::notFound();
        }

        $this->attributes = $fresh->getAttributes();
        $this->readFilter = $fresh->readFilter;
        $this->syncOriginal();

        return $this;
    }

    /**
     * Clone into a new UNSAVED instance, dropping the primary key (and
     * timestamps when managed) plus any extra $except columns.
     *
     * @param list<string> $except
     */
    public function replicate(array $except = []): static
    {
        $drop = array_merge(
            [$this->primaryKey],
            $this->timestamps ? [$this->getCreatedAtColumn(), $this->getUpdatedAtColumn()] : [],
            $except,
        );

        $attributes = $this->attributes;
        foreach ($drop as $key) {
            unset($attributes[$key]);
        }

        $clone = new static(); // @phpstan-ignore-line — concrete subclass at runtime
        $clone->attributes = $attributes;
        $clone->exists = false;

        return $clone;
    }

    /**
     * The attributes with their casts applied, then the loaded relations: a
     * model through its own toArray(), a collection through Collection::toArray(),
     * an unloaded relation not at all. $visible (when set) and $hidden filter
     * attributes and relation names alike.
     *
     * A model already being serialized in this call (a child holding its parent
     * as a loaded relation) serializes as its attributes only, so a cycle ends.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [];
        foreach (array_keys($this->attributes) as $key) {
            if ($this->isSerializable($key)) {
                $value = $this->getAttribute($key);
                $result[$key] = $value instanceof DateTimeInterface && $this->isDateCast($key)
                    ? $this->serializeDate($value)
                    : $value;
            }
        }

        if ($this->serializing) {
            return $result;
        }

        $this->serializing = true;

        try {
            foreach ($this->relations as $name => $related) {
                if ($this->isSerializable($name)) {
                    $result[$name] = self::relationToArray($related);
                }
            }
        } finally {
            $this->serializing = false;
        }

        return $result;
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    // ========================================================================
    // TIMESTAMPS
    // ========================================================================

    public function getCreatedAtColumn(): string
    {
        return 'created_at';
    }

    public function getUpdatedAtColumn(): string
    {
        return 'updated_at';
    }

    /**
     * The string a date cast takes in toArray() and JSON: ISO-8601 in UTC with
     * microseconds, `2026-03-04T05:06:07.000000Z` (`HasAttributes::serializeDate()`,
     * which is `Carbon::toJSON()` since Laravel 7). Override it to change the format.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $this->inUtc(DateTimeImmutable::createFromInterface($date))
            ->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Dispatch a Model event on the slot's dispatcher. With none set, or while
     * silent, nothing fires and the operation goes on. Returns false when an
     * `-ing` event was cancelled. A listener that throws is not swallowed.
     */
    protected function fireModelEvent(ModelEvent $event): bool
    {
        $dispatcher = static::$dispatcher;

        if (static::$mutedEvents > 0 || !$dispatcher instanceof EventDispatcherInterface) {
            return true;
        }

        $dispatcher->dispatch($event);

        return !$event instanceof CancellableModelEvent || !$event->isCancelled();
    }

    /**
     * Add a wrapper listener for one event class at priority 0. The wrapper
     * runs the callable only for this exact class, and translates a `false`
     * return of an `-ing` event into cancel(): `false` is never mapped onto
     * PSR-14 directly. Needs a dispatcher that can add listeners.
     *
     * @param class-string $eventClass
     */
    protected static function registerModelEvent(string $eventClass, callable $callback): void
    {
        $dispatcher = static::$dispatcher;

        if (!$dispatcher instanceof ListenerDispatcher) {
            throw new LogicException(sprintf(
                'Cannot register a %s listener on %s: the Model slot needs a Symfony event dispatcher. Call Model::setEventDispatcher() first.',
                $eventClass,
                static::class,
            ));
        }

        $class = static::class;
        $wrapper = static function (ModelEvent $event) use ($callback, $class): void {
            if ($event->model::class !== $class) {
                return;
            }

            if ($callback($event->model) === false && $event instanceof CancellableModelEvent) {
                $event->cancel();
            }
        };

        $dispatcher->addListener($eventClass, $wrapper, 0);
        static::$listeners[$class][] = [$eventClass, $wrapper];
    }

    /**
     * Build a query with every attribute applied as an equality WHERE.
     *
     * @param array<string, mixed> $attributes
     *
     * @return ModelQuery<static>
     */
    protected static function queryWhereAll(array $attributes): ModelQuery
    {
        $query = static::query();

        foreach ($attributes as $column => $value) {
            $query->where($column, $value);
        }

        return $query;
    }

    // ========================================================================
    // RELATIONSHIPS
    // ========================================================================

    /**
     * @param class-string<Model> $related
     */
    protected function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        $instance = new $related(); // @phpstan-ignore-line — $related is a concrete Model subclass
        $foreignKey ??= $this->guessForeignKey(static::class, $this->primaryKey);
        $localKey ??= $this->primaryKey;

        return new HasMany($instance->newQuery(), $this, $foreignKey, $localKey);
    }

    /**
     * @param class-string<Model> $related
     */
    protected function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        $instance = new $related(); // @phpstan-ignore-line — $related is a concrete Model subclass
        $foreignKey ??= $this->guessForeignKey(static::class, $this->primaryKey);
        $localKey ??= $this->primaryKey;

        return new HasOne($instance->newQuery(), $this, $foreignKey, $localKey);
    }

    /**
     * @param class-string<Model> $related
     */
    protected function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): BelongsTo
    {
        $instance = new $related(); // @phpstan-ignore-line — $related is a concrete Model subclass
        $ownerKey ??= $instance->getKeyName();
        $foreignKey ??= $this->guessForeignKey($related, $ownerKey);

        return new BelongsTo($instance->newQuery(), $this, $foreignKey, $ownerKey);
    }

    /**
     * @param class-string<Model> $related
     */
    protected function belongsToMany(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
    ): BelongsToMany {
        $instance = new $related(); // @phpstan-ignore-line — $related is a concrete Model subclass
        $parentKey ??= $this->primaryKey;
        $relatedKey ??= $instance->getKeyName();
        $foreignPivotKey ??= $this->guessForeignKey(static::class, $this->primaryKey);
        $relatedPivotKey ??= $this->guessForeignKey($related, $relatedKey);
        $table ??= $this->guessPivotTable(static::class, $related);

        return new BelongsToMany($instance->newQuery(), $this, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey);
    }

    /**
     * @param class-string<Model> $class
     */
    protected function guessForeignKey(string $class, string $key): string
    {
        return $this->snakeShortName($class) . '_' . $key;
    }

    /**
     * @param class-string<Model> $a
     * @param class-string<Model> $b
     */
    protected function guessPivotTable(string $a, string $b): string
    {
        $names = [$this->snakeShortName($a), $this->snakeShortName($b)];
        sort($names);

        return implode('_', $names);
    }

    protected function snakeShortName(string $class): string
    {
        $position = strrpos($class, '\\');
        $short = $position === false ? $class : substr($class, $position + 1);

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
    }

    protected function performInsert(): bool
    {
        if ($this->timestamps) {
            $now = $this->freshTimestamp();
            $this->attributes[$this->getCreatedAtColumn()] ??= $now;
            $this->attributes[$this->getUpdatedAtColumn()] ??= $now;
        }

        // Through the builder, so the table and every attribute key are checked
        // before the record reaches the connection.
        $id = QueryBuilder::on($this->resolveConnection(), $this->getTable())->insert($this->attributesForInsert());

        if ($this->incrementing) {
            $this->attributes[$this->primaryKey] = $id;
        }

        $this->exists = true;
        $this->syncOriginal();

        return true;
    }

    /**
     * Write the dirty attributes only, as Eloquent does: a copy read before
     * another process wrote the row does not put the columns it never changed
     * back. With nothing dirty no SQL runs and the timestamp is not touched.
     */
    protected function performUpdate(): bool
    {
        if (!$this->isDirty()) {
            return true;
        }

        if ($this->timestamps) {
            $this->attributes[$this->getUpdatedAtColumn()] = $this->freshTimestamp();
        }

        $key = $this->requireKey();
        $written = $this->queryOfTheRow($key)->update($this->attributesForUpdate());

        // MySQL answers zero also when nothing changed, so the row says which it was.
        // Locked, so a transaction does not answer with the row of before.
        if (0 === $written && !$this->queryOfTheRow($key)->toBuilder()->lockForUpdate()->exists()) {
            throw self::notFound();
        }

        $this->syncOriginal();

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributesForInsert(): array
    {
        $attributes = $this->attributes;

        if ($this->incrementing) {
            unset($attributes[$this->primaryKey]);
        }

        return $this->castAttributesForStorage($attributes);
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributesForUpdate(): array
    {
        $attributes = $this->getDirty();
        unset($attributes[$this->primaryKey]);

        return $this->castAttributesForStorage($attributes);
    }

    protected function freshTimestamp(): string
    {
        return $this->inUtc(new DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    /**
     * The cast declared for $key. With $timestamps on, the created and updated
     * columns are `datetime` unless $casts says otherwise (`HasAttributes::getDates()`).
     */
    private function castType(string $key): ?string
    {
        if (isset($this->casts[$key])) {
            return $this->casts[$key];
        }

        if ($this->timestamps && ($key === $this->getCreatedAtColumn() || $key === $this->getUpdatedAtColumn())) {
            return 'datetime';
        }

        return null;
    }

    /**
     * The decimal places of a `decimal:N` cast, or null for any other one.
     */
    private function decimalPlaces(string $cast): ?int
    {
        return preg_match('/^decimal:(\d+)$/', $cast, $parts) ? (int) $parts[1] : null;
    }

    /**
     * Whether $key carries a date cast that yields a date object (`timestamp`
     * stays an int, as in `HasAttributes::isDateCastable()`).
     */
    private function isDateCast(string $key): bool
    {
        return in_array($this->castType($key), ['datetime', 'immutable_datetime', 'date'], true);
    }

    /**
     * Warn, through the error-log PSR-3 fallback (FW-015), that an occupied
     * slot was replaced. Advisory: it never throws, the replacement goes on.
     */
    private static function warnSlotReplaced(string $member): void
    {
        try {
            (new ErrorLogFallbackLogger())->warning(
                'The Model slot {slot} already held another {member}; it was replaced. A plugin with its own kernel declares its own PluginModel that uses OwnsModelSlot.',
                ['slot' => static::class, 'member' => $member],
            );
        } catch (Throwable) {
            // The warning is advisory: the replacement goes on.
        }
    }

    /**
     * A relationship method is a zero-arg, non-static method declared on a
     * subclass (not on Model itself) and not a query scope.
     */
    private function isRelationMethod(string $name): bool
    {
        if ($name === '' || str_starts_with($name, 'scope') || !method_exists($this, $name)) {
            return false;
        }

        $method = new ReflectionMethod($this, $name);

        return $method->getDeclaringClass()->getName() !== self::class
            && !$method->isStatic()
            && $method->getNumberOfRequiredParameters() === 0;
    }

    private static function notFound(): MiddagNotFoundException
    {
        return new MiddagNotFoundException(sprintf('%s not found for the given key.', static::class));
    }

    /**
     * Before a write by id: a row that the global scopes hide answers as one
     * that does not exist.
     *
     * @return array<string, mixed> the values that the row has to hold still, which go in the
     *                              condition of the write, so a change in between is not written over
     *
     * @throws MiddagNotFoundException when it does
     */
    private function assertReachable(): array
    {
        $key = $this->requireKey();
        $read = $this->original[$this->primaryKey] ?? null;
        $sameRow = is_scalar($key) && is_scalar($read) ? (string) $key === (string) $read : $key === $read;

        $held = ($this->readFilter ?? ReadFilter::unknown())->reaches($this, $key, $sameRow, $this->original);

        return $held ?? throw self::notFound();
    }

    /**
     * @return ModelQuery<static>
     */
    private function queryOfTheRow(mixed $key): ModelQuery
    {
        $query = $this->newModelQuery()->where($this->primaryKey, $key);

        foreach ($this->heldByRow as $column => $value) {
            $query->where($column, $value);
        }

        return $query;
    }

    private function requireKey(): mixed
    {
        $key = $this->getKey();

        if ($key === null) {
            throw new LogicException(sprintf('Cannot persist %s without a "%s" value.', static::class, $this->primaryKey));
        }

        return $key;
    }

    // ========================================================================
    // CASTS & SERIALIZATION
    // ========================================================================

    private function castAttribute(string $key, mixed $value): mixed
    {
        $cast = $this->castType($key);

        if ($value === null || $cast === null) {
            return $value;
        }

        if (enum_exists($cast)) {
            return $value instanceof $cast ? $value : $cast::from($value); // @phpstan-ignore-line — $cast is a backed enum; $value is its scalar DB value
        }

        $places = $this->decimalPlaces($cast);

        if (null !== $places) {
            return ExactNumber::of($value, $places);
        }

        return match ($cast) {
            'int', 'integer' => (int) $value,
            'float', 'double', 'real' => (float) $value,
            'bool', 'boolean' => (bool) $value,
            'string' => $this->asString($value),
            'datetime', 'immutable_datetime' => $this->asDateTime($value),
            'date' => $this->asDay($value),
            'timestamp' => $this->asDateTime($value)->getTimestamp(),
            'array', 'json' => $this->asArray($value),
            default => $value,
        };
    }

    /**
     * The custom cast declared for $key, or null when the entry is a built-in
     * name, a backed enum or absent (those take the fixed path).
     *
     * A cast is a class implementing {@see CastsAttributes}. Instances are
     * cached per class in this model's slot and built through the bound
     * container when it can supply them, falling back to `new`.
     */
    private function customCast(string $key): ?CastsAttributes
    {
        $cast = $this->casts[$key] ?? null;

        if ($cast === null || !is_a($cast, CastsAttributes::class, true)) {
            return null;
        }

        /** @var class-string<CastsAttributes> $cast */
        if (isset(static::$castInstances[$cast])) {
            return static::$castInstances[$cast];
        }

        if (static::$castResolver instanceof ContainerInterface && static::$castResolver->has($cast)) {
            /** @var CastsAttributes $instance */
            $instance = static::$castResolver->get($cast);
        } else {
            $instance = new $cast();
        }

        return static::$castInstances[$cast] = $instance;
    }

    private function isSerializable(string $name): bool
    {
        return ($this->visible === [] || in_array($name, $this->visible, true))
            && !in_array($name, $this->hidden, true);
    }

    private static function relationToArray(mixed $related): mixed
    {
        if ($related instanceof self || $related instanceof Collection) {
            return $related->toArray();
        }

        if (is_array($related)) {
            return array_map(static fn (mixed $item): mixed => self::relationToArray($item), $related);
        }

        return $related;
    }

    private function asString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        throw new InvalidArgumentException('Cannot cast a non-scalar value to string.');
    }

    /**
     * The instant that a value of a date cast says. The database keeps instants
     * in UTC with no zone in the text, so a text that names no zone is in UTC,
     * whatever the zone of the server. One that names its zone, and an object,
     * say their own.
     */
    private function asDateTime(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        $utc = new DateTimeZone('UTC');

        if (is_numeric($value)) {
            return (new DateTimeImmutable('now', $utc))->setTimestamp((int) $value);
        }

        if (is_string($value)) {
            return new DateTimeImmutable($value, $utc);
        }

        throw new InvalidArgumentException('Cannot cast the given value to a datetime.');
    }

    /**
     * The day that a value says in its own zone, at 00:00 in UTC. A day has no
     * zone, so it is never converted: it reads the same on every server.
     */
    private function asDay(mixed $value): DateTimeImmutable
    {
        return new DateTimeImmutable($this->asDateTime($value)->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    private function inUtc(DateTimeImmutable $instant): DateTimeImmutable
    {
        return $instant->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @return array<int|string, mixed>
     */
    private function asArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        }

        return [];
    }

    /**
     * `$attributes` with every object cloned, so a mutable value changed in
     * place after the read or the save (a `DateTime`) still reads as dirty.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private static function detached(array $attributes): array
    {
        foreach ($attributes as $key => $value) {
            // An enum is immutable and cannot be cloned, nor can an object whose class forbids it.
            if (\is_object($value) && !$value instanceof UnitEnum && (new ReflectionObject($value))->isCloneable()) {
                $attributes[$key] = clone $value;
            }
        }

        return $attributes;
    }

    /**
     * Whether `$value` stores as the original value of `$key`: the same
     * value, or the same stored form (a cast value and its column, an integer
     * and its numeric string).
     */
    private function originalIsEquivalent(string $key, mixed $value): bool
    {
        $original = $this->original[$key];

        if ($value === $original) {
            return true;
        }

        if (null === $value || null === $original) {
            return false;
        }

        $current = $this->castAttributeForStorage($key, $value);
        $stored = $this->castAttributeForStorage($key, $original);

        if (\is_scalar($current) && \is_scalar($stored)) {
            return (string) $current === (string) $stored;
        }

        return $current == $stored;
    }

    /**
     * Serialise rich attribute values (backed enums, arrays) to their DB-storable
     * scalar form before insert/update. Plain scalars pass through untouched.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private function castAttributesForStorage(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $value) {
            $result[$key] = $this->castAttributeForStorage($key, $value);
        }

        return $result;
    }

    private function castAttributeForStorage(string $key, mixed $value): mixed
    {
        $cast = $this->castType($key);

        if ($value === null || $cast === null || $this->customCast($key) instanceof CastsAttributes) {
            // A custom cast already ran at assignment: the attribute is stored form.
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        $places = $this->decimalPlaces($cast);

        if (null !== $places) {
            return ExactNumber::of($value, $places);
        }

        $stored = match ($cast) {
            'datetime', 'immutable_datetime' => $this->inUtc($this->asDateTime($value))->format('Y-m-d H:i:s'),
            'date' => $this->asDateTime($value)->format('Y-m-d'),
            'timestamp' => $this->asDateTime($value)->getTimestamp(),
            default => $value,
        };

        if (is_array($stored)) {
            return json_encode($stored, JSON_THROW_ON_ERROR);
        }

        return $stored;
    }
}

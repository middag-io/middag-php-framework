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

use Middag\Framework\Persistence\Contract\CastsAttributes;
use Middag\Framework\Persistence\Contract\ConnectionResolverInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The seven static members of the Model slot (FW-016, FW-013).
 *
 * PHP gives each class that uses a trait its own storage for the trait's
 * static properties, and {@see Model} reads every member through `static::`. A
 * plugin therefore declares `abstract class PluginModel extends Model { use
 * OwnsModelSlot; }` and extends it for its models: `PluginModel::setConnection()`
 * and `PluginModel::setEventDispatcher()` write that plugin's slot and never
 * another plugin's. The members are `protected static`, because `static::`
 * from the parent would throw on a `private static` one.
 *
 * Laravel keeps the same state as statics redeclared per class
 * (`Illuminate\Database\Eloquent\Model::$resolver`, `HasEvents::$dispatcher`,
 * `HasGlobalScopes`); the trait makes the redeclaration one line and keeps the
 * seven members from being redeclared in part. A new per-class registry is
 * added here and to the closed static list of FW-016 in the same change.
 *
 * @api
 */
trait OwnsModelSlot
{
    /** The connection resolver of the slot. */
    protected static ?ConnectionResolverInterface $resolver = null;

    /**
     * Optional PSR container used to instantiate custom cast classes. When
     * null (the standalone default), casts are built with `new`.
     */
    protected static ?ContainerInterface $castResolver = null;

    /**
     * Cache of resolved custom cast instances, by class name. Casts are
     * stateless and reused across every model, so each class is built at most
     * once per slot.
     *
     * @var array<class-string<CastsAttributes>, CastsAttributes>
     */
    protected static array $castInstances = [];

    /** The Model event dispatcher of the slot; with none, a Model fires no event. */
    protected static ?EventDispatcherInterface $dispatcher = null;

    /**
     * Global scopes by model class, then by identifier.
     *
     * @var array<class-string, array<string, mixed>>
     */
    protected static array $globalScopes = [];

    /**
     * The listener wrappers the registration helpers added, by model class, so
     * that flushing removes exactly those.
     *
     * @var array<class-string, list<array{0: class-string, 1: callable}>>
     */
    protected static array $listeners = [];

    /** The counter of `Model::withoutEvents()`: events are silent while it is above zero. */
    protected static int $mutedEvents = 0;
}

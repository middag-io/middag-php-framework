<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Where an application with no host keeps the turn and the state of its
 * schedules (FW-008, Scheduler). A schedule does not start without it.
 *
 * - `$lock` gives the turn: one run of each schedule at a time, in every
 *   process that shares its store. A store on files ({@see FlockStore}) serves
 *   one server only. With more than one, use a store that they share, such as
 *   the database or Redis.
 * - `$state` remembers what ran, so that the time lost while no worker was
 *   running gives one run. It is a cache that a deploy does not empty and that
 *   every server shares: the database or Redis, or files on one server.
 *
 * It needs `symfony/lock`, which the framework only suggests.
 *
 * @api
 */
final readonly class ScheduleOptions
{
    public function __construct(
        public LockFactory $lock,
        public CacheInterface $state,
    ) {}
}

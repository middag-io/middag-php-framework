<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The Symfony `Session` over a {@see HostSessionStorage}.
 *
 * When the storage does not support a change of the session id, `invalidate()`
 * and `migrate()` throw {@see HostSessionOwnedException} before they touch the
 * storage. Symfony's `Session::invalidate()` clears the storage first and fails
 * later, in `regenerate()`, which would leave a wiped session behind a failed
 * call. On a storage that supports it, both run exactly as in Symfony.
 *
 * @api
 */
class HostSession extends Session
{
    public function __construct(
        private readonly HostSessionStorage $hostStorage,
        ?AttributeBagInterface $attributes = null,
        ?FlashBagInterface $flashes = null,
        ?callable $usageReporter = null,
    ) {
        parent::__construct($hostStorage, $attributes, $flashes, $usageReporter);
    }

    public function invalidate(?int $lifetime = null): bool
    {
        $this->assertIdIsOurs();

        return parent::invalidate($lifetime);
    }

    public function migrate(bool $destroy = false, ?int $lifetime = null): bool
    {
        $this->assertIdIsOurs();

        return parent::migrate($destroy, $lifetime);
    }

    private function assertIdIsOurs(): void
    {
        if (!$this->hostStorage->supportsRegenerate()) {
            throw new HostSessionOwnedException('The host owns the session id; it cannot be changed from here.');
        }
    }
}

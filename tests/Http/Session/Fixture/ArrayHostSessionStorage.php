<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session\Fixture;

use Middag\Framework\Http\Session\HostSessionInactiveException;
use Middag\Framework\Http\Session\HostSessionOwnedException;
use Middag\Framework\Http\Session\HostSessionStorage;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A host storage over an array: the host session can be closed, and the
 * answers to `supportsRegenerate()` and `supportsSave()` are set by the test.
 *
 * @internal
 */
final class ArrayHostSessionStorage extends MockArraySessionStorage implements HostSessionStorage
{
    public bool $active = true;

    /** @var array<string, mixed> what `save()` wrote to the host store */
    public array $store = [];

    public function __construct(
        private readonly bool $regenerate = false,
        private readonly bool $save = false,
    ) {
        parent::__construct();
    }

    public function hostSessionActive(): bool
    {
        return $this->active;
    }

    public function supportsRegenerate(): bool
    {
        return $this->regenerate;
    }

    public function supportsSave(): bool
    {
        return $this->save;
    }

    public function start(): bool
    {
        $this->assertActive();

        return parent::start();
    }

    public function getBag(string $name): SessionBagInterface
    {
        $this->assertActive();

        return parent::getBag($name);
    }

    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        if (!$this->regenerate) {
            throw new HostSessionOwnedException('The host owns the session id.');
        }

        return parent::regenerate($destroy, $lifetime);
    }

    public function save(): void
    {
        if (!$this->save) {
            return;
        }

        // The bags hold references into the data, so it is current.
        $this->store = $this->data;
    }

    /**
     * What the host store holds for an attribute after `save()`.
     */
    public function persisted(string $name): mixed
    {
        $attributes = $this->store['_sf2_attributes'] ?? [];

        return \is_array($attributes) ? ($attributes[$name] ?? null) : null;
    }

    private function assertActive(): void
    {
        if (!$this->active) {
            throw new HostSessionInactiveException('The host session is closed.');
        }
    }
}

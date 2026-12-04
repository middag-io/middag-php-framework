<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client\Support;

use Closure;
use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\DestinationGuardInterface;

/**
 * A guard for tests: some host names are mapped to an address (for instance a
 * name that no DNS knows, mapped to the loopback server), everything else goes
 * to the real {@see DefaultDestinationGuard}. It records every call.
 *
 * @internal
 */
final class ScriptedGuard implements DestinationGuardInterface
{
    /** @var list<string> */
    public array $pinned = [];

    /** @var list<string> */
    public array $connected = [];

    private readonly DefaultDestinationGuard $default;

    /** @var null|Closure(int, string): ?string */
    private ?Closure $override = null;

    /**
     * @param array<string, string> $map host name => the address to pin
     */
    public function __construct(private readonly array $map = [])
    {
        $this->default = new DefaultDestinationGuard();
    }

    /**
     * @param Closure(int $call, string $host): ?string $override returns an address to pin, or null to fall through
     */
    public function overridePin(Closure $override): self
    {
        $this->override = $override;

        return $this;
    }

    public function pin(string $host, string $url): string
    {
        $call = \count($this->pinned);
        $this->pinned[] = $host;

        if ($this->override instanceof Closure && null !== ($ip = ($this->override)($call, $host))) {
            return $ip;
        }

        return $this->map[$host] ?? $this->default->pin($host, $url);
    }

    public function assertConnected(string $ip, string $url): void
    {
        $this->connected[] = $ip;

        // A loopback connection is accepted only when the test mapped a name to it.
        if (\in_array($ip, $this->map, true)) {
            return;
        }

        $this->default->assertConnected($ip, $url);
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Bootstrap;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;

/**
 * The maintenance of an application with no host, declared in a file: while the
 * file is there, the application stands down. `maintenance:on` and
 * `maintenance:off` write and remove it; an empty file made by hand
 * counts too. The path is absolute, because a command and a web request do not
 * start in the same directory. With more than one server, give each the same
 * file or bind a gate of your own.
 *
 * The declared end only says when to try again: a maintenance past it goes on
 * until somebody turns it off.
 *
 * @api
 */
final readonly class FileMaintenanceGate implements MaintenanceGateInterface
{
    public function __construct(public string $path)
    {
        if (!str_starts_with($path, '/') && 1 !== preg_match('#^[A-Za-z]:[\\\/]#', $path)) {
            throw new InvalidArgumentException('The path of the maintenance file is absolute.');
        }
    }

    public function isUnderMaintenance(): bool
    {
        // A worker lives long enough to have the old answer in the cache of PHP.
        clearstatcache(true, $this->path);

        return file_exists($this->path);
    }

    public function declare(string $reason, string $by, DateTimeInterface $until): void
    {
        $contents = json_encode(['reason' => $reason, 'by' => $by, 'until' => $until->format(DateTimeInterface::ATOM)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if (false === @file_put_contents($this->path, $contents . "\n", LOCK_EX)) {
            throw new MiddagInfrastructureException(sprintf('The maintenance file "%s" could not be written.', $this->path));
        }
    }

    public function lift(): void
    {
        if ($this->isUnderMaintenance() && !@unlink($this->path)) {
            throw new MiddagInfrastructureException(sprintf('The maintenance file "%s" could not be removed.', $this->path));
        }
    }

    /**
     * The declared end; null when the file says none, as one made by hand.
     */
    public function until(): ?DateTimeImmutable
    {
        $declared = json_decode((string) @file_get_contents($this->path), true);
        $until = \is_array($declared) ? ($declared['until'] ?? null) : null;

        if (!\is_string($until)) {
            return null;
        }

        return DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $until) ?: null;
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Contract\Fixture;

use Middag\Framework\Kernel\Contract\FailedModuleRegistryInterface;
use Throwable;

/**
 * A request-scoped registry of failed modules, as a host keeps one.
 *
 * @internal
 */
final class InMemoryFailedModuleRegistry implements FailedModuleRegistryInterface
{
    /** @var array<string, array{exception: Throwable, distribution: string, message: string, timestamp: int}> */
    private array $failed = [];

    public function register(string $slug, Throwable $exception, string $distribution): void
    {
        $this->failed[$slug] = [
            'exception' => $exception,
            'distribution' => $distribution,
            'message' => $exception->getMessage(),
            'timestamp' => time(),
        ];
    }

    public function has(string $slug): bool
    {
        return isset($this->failed[$slug]);
    }

    public function all(): array
    {
        return $this->failed;
    }
}

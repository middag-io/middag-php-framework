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
use Middag\Framework\Kernel\Contract\LoaderFailurePolicyInterface;
use Throwable;

/**
 * A loader failure policy over a failed-module registry, as a host binds one:
 * a class belongs to the module named by the segment after `Modules\`; a
 * failure of a module in an isolated distribution is recorded and isolated,
 * any other failure is rethrown.
 *
 * @internal
 */
final readonly class SlugLoaderFailurePolicy implements LoaderFailurePolicyInterface
{
    /**
     * @param list<string> $isolatedDistributions
     */
    public function __construct(
        private FailedModuleRegistryInterface $registry,
        private array $isolatedDistributions,
        private string $distribution,
    ) {}

    public function shouldSkipClass(string $class): bool
    {
        $slug = $this->slugOf($class);

        return null !== $slug && $this->registry->has($slug);
    }

    public function isolateOrThrow(string $artifact, string $class, Throwable $throwable): bool
    {
        $slug = $this->slugOf($class);

        if (null === $slug || !\in_array($this->distribution, $this->isolatedDistributions, true)) {
            throw $throwable;
        }

        $this->registry->register($slug, $throwable, $this->distribution);

        return true;
    }

    private function slugOf(string $class): ?string
    {
        return 1 === preg_match('/\\\Modules\\\([^\\\]+)\\\/', $class, $match) ? strtolower($match[1]) : null;
    }
}

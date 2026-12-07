<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Closure;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;

use function sys_get_temp_dir;
use function uniqid;

/**
 * The cache adapter conformance kit run against the standalone default, the
 * filesystem adapter built by {@see CacheBindings}.
 *
 * @internal
 */
#[CoversNothing]
final class CacheAdapterDefaultsTest extends CacheAdapterConformanceTestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if (null !== $this->directory) {
            (new Filesystem())->remove($this->directory);
            $this->directory = null;
        }
    }

    protected function createAdapter(): AdapterInterface
    {
        $this->directory ??= sys_get_temp_dir() . '/middag-cache-conformance-' . uniqid('', true);

        return CacheBindings::createFilesystemAdapter(CacheBindings::poolDirectory($this->directory), 'conformance');
    }

    protected function createMisconfigured(): Closure
    {
        return static fn (): FilesystemAdapter => CacheBindings::createFilesystemAdapter('', 'conformance');
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Shared\Util\Environment;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/** A copy of the small application of a set, thrown away when the case ends. */
final readonly class TemporaryProject
{
    private function __construct(public string $directory) {}

    public static function from(string $application): self
    {
        $directory = sys_get_temp_dir() . '/middag-cases-' . bin2hex(random_bytes(6));
        (new Filesystem())->mirror($application, $directory);

        return new self((string) realpath($directory));
    }

    public function remove(): void
    {
        (new Filesystem())->remove($this->directory);
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}

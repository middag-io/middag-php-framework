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

use LogicException;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Contract\FacadeLoaderInterface;
use ReflectionClass;

/**
 * A host facade loader over a fixed list of found classes, keyed by short
 * name as the contract says.
 *
 * @internal
 */
final readonly class ShortNameFacadeLoader implements FacadeLoaderInterface
{
    /**
     * @param list<class-string<FacadeInterface>> $found
     */
    public function __construct(private array $found) {}

    public function load(): void {}

    public function getDefinitions(): array
    {
        $definitions = [];

        foreach ($this->found as $class) {
            $key = (new ReflectionClass($class))->getShortName();

            if (isset($definitions[$key]) && $definitions[$key] !== $class) {
                throw new LogicException(\sprintf('The facades "%s" and "%s" share the short name "%s".', $definitions[$key], $class, $key));
            }

            $definitions[$key] = $class;
        }

        return $definitions;
    }
}

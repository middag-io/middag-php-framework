<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Container;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Test-only access to private services: publishes the listed ids, so a test
 * can read a binding by id after the compile. The framework itself never
 * makes these ids public; only tests register this pass.
 *
 * It runs after the framework's visibility pass (-16) and before Symfony
 * removes unused private services, so a listed id survives the compile.
 *
 * @internal
 */
final readonly class PublishForTestPass implements CompilerPassInterface
{
    /**
     * @param list<string> $ids
     */
    private function __construct(
        private array $ids,
    ) {}

    /** Register the pass on `$container` for the given ids, before it compiles. */
    public static function publish(ContainerBuilder $container, string ...$ids): void
    {
        $container->addCompilerPass(new self(array_values($ids)), PassConfig::TYPE_BEFORE_OPTIMIZATION, -64);
    }

    public function process(ContainerBuilder $container): void
    {
        foreach ($this->ids as $id) {
            if ($container->hasAlias($id)) {
                $container->getAlias($id)->setPublic(true);
            } elseif ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            }
        }
    }
}

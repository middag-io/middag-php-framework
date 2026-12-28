<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Middag\Framework\Kernel\StartErrors;
use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\Compiler\DefinitionErrorExceptionPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * Symfony's check of the services that cannot be built, such as one that asks
 * for an interface nobody binds, which stops at the first one. Here it is asked
 * again without the ones already told, until it finds no other; then the start
 * stops with everything that the compile kept in {@see StartErrors}.
 *
 * @internal
 */
final class DefinitionErrorsPass extends DefinitionErrorExceptionPass
{
    /** @var array<int, Definition> the services with an error, by object id */
    private array $found = [];

    /** @var array<int, Definition> the ones already told */
    private array $told = [];

    public function __construct(private readonly StartErrors $errors) {}

    public function process(ContainerBuilder $container): void
    {
        $this->told = [];

        do {
            $this->found = [];
        } while ($this->tellsOne($container));

        $this->errors->stop();
    }

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        if ($value instanceof Definition && $value->hasErrors()) {
            if (isset($this->told[spl_object_id($value)])) {
                return AbstractRecursivePass::processValue($value, $isRoot);
            }

            $this->found[spl_object_id($value)] = $value;
        }

        return parent::processValue($value, $isRoot);
    }

    /**
     * Ask Symfony for one more error, and keep it.
     */
    private function tellsOne(ContainerBuilder $container): bool
    {
        try {
            parent::process($container);

            return false;
        } catch (RuntimeException $runtimeException) {
            $this->errors->add($runtimeException);
        }

        foreach ($this->found as $key => $definition) {
            $messages = $definition->getErrors();

            if (reset($messages) === $runtimeException->getMessage()) {
                $this->told[$key] = $definition;

                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Middag\Framework\Kernel\StartErrors;
use Symfony\Component\DependencyInjection\Compiler\CheckExceptionOnInvalidReferenceBehaviorPass;
use Symfony\Component\DependencyInjection\Compiler\DefinitionErrorExceptionPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Symfony's check that every reference points to a service, which stops at the
 * first one. Here it goes on, and {@see DefinitionErrorsPass}, a few passes
 * later, throws all of them.
 *
 * @internal
 */
final class MissingReferencesPass extends CheckExceptionOnInvalidReferenceBehaviorPass
{
    public function __construct(public readonly StartErrors $errors) {}

    /**
     * Put the two passes that collect in the place of Symfony's, which keeps
     * the position of each one in the compile. Idempotent.
     */
    public static function register(ContainerBuilder $container): void
    {
        $config = $container->getCompilerPassConfig();
        $passes = $config->getRemovingPasses();
        $errors = new StartErrors();
        $references = null;
        $definitions = null;

        foreach ($passes as $index => $pass) {
            if ($pass instanceof self) {
                return;
            }

            if ($pass::class === parent::class) {
                $references = $index;
            } elseif ($pass::class === DefinitionErrorExceptionPass::class) {
                $definitions = $index;
            }
        }

        // One collects and the other throws: replace both or none.
        if ($references === null || $definitions === null) {
            return;
        }

        $passes[$references] = new self($errors);
        $passes[$definitions] = new DefinitionErrorsPass($errors);
        $config->setRemovingPasses($passes);
        $errors->wait();
    }

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        try {
            return parent::processValue($value, $isRoot);
        } catch (ServiceNotFoundException $serviceNotFoundException) {
            if (!$value instanceof Reference) {
                throw $serviceNotFoundException;
            }

            $this->errors->add($serviceNotFoundException);

            return $value;
        }
    }
}

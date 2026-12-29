<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Tests\Cases\Log\App\src\Line;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    if (Line::$names !== [] || Line::$shapes !== []) {
        $container->services()->set(SecretRedactorInterface::class, DefaultSecretRedactor::class)->args([Line::$names, Line::$shapes]);
    }
};

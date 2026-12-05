<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;

/**
 * A transport with no configured retry strategy retries the way FrameworkBundle's
 * default does (3 retries, 1000 ms, multiplier 2, no maximum, jitter 0.1), in the
 * container and in the standalone runtime. `MultiplierRetryStrategy`'s own
 * constructor default has multiplier 1, so `new MultiplierRetryStrategy()` is not it.
 *
 * @internal
 */
#[CoversClass(TransportOptions::class)]
#[CoversClass(MessengerConfigurator::class)]
final class RetryDefaultsParityTest extends TestCase
{
    private const array FRAMEWORK_BUNDLE_DEFAULTS = [
        'maxRetries' => 3,
        'delayMilliseconds' => 1000,
        'multiplier' => 2.0,
        'maxDelayMilliseconds' => 0,
        'jitter' => 0.1,
    ];

    #[Test]
    public function theSharedDefaultsAreFrameworkBundles(): void
    {
        self::assertSame(self::FRAMEWORK_BUNDLE_DEFAULTS, $this->values(TransportOptions::defaultRetryStrategy()));
    }

    #[Test]
    public function theConfiguratorsDefaultStrategyEqualsTheFrameworkBundleDefaults(): void
    {
        $container = new ContainerBuilder();
        MessengerDefinitions::register($container);
        MessengerConfigurator::configure($container, new MessengerOptions(transports: ['async' => new TransportOptions('in-memory://')]));

        $arguments = $container->getDefinition('messenger.retry.multiplier_retry_strategy.async')->getArguments();

        self::assertSame(
            array_values(self::FRAMEWORK_BUNDLE_DEFAULTS),
            [$arguments['index_0'], $arguments['index_1'], (float) $arguments['index_2'], $arguments['index_3'], $arguments['index_4']],
        );
    }

    /**
     * @return array<string, float|int>
     */
    private function values(MultiplierRetryStrategy $strategy): array
    {
        $values = [];

        foreach (array_keys(self::FRAMEWORK_BUNDLE_DEFAULTS) as $property) {
            $values[$property] = (new ReflectionProperty(MultiplierRetryStrategy::class, $property))->getValue($strategy);
        }

        return $values;
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Bootstrap;

use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\ConfigOrigin;
use Middag\Framework\Kernel\Enum\ConfigSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(EnvConfigResolver::class)]
final class EnvConfigResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['STRIPE_SECRETKEY'], $_ENV['STRIPE_SECRETKEY_BR']);
    }

    public function testReadsEnvByUppercaseKey(): void
    {
        $_ENV['STRIPE_SECRETKEY'] = 'sk_test_123';
        $resolver = new EnvConfigResolver();

        self::assertSame('sk_test_123', $resolver->get('stripe_secretkey'));
    }

    public function testEntityScopedKeyTakesPrecedenceOverGlobal(): void
    {
        $_ENV['STRIPE_SECRETKEY'] = 'global';
        $_ENV['STRIPE_SECRETKEY_BR'] = 'br_specific';
        $resolver = new EnvConfigResolver();

        self::assertSame('br_specific', $resolver->get('stripe_secretkey', 'br'));
    }

    public function testFallsBackToOverridesWhenEnvAbsent(): void
    {
        $resolver = new EnvConfigResolver(['STRIPE_SECRETKEY' => 'from_overrides']);

        self::assertSame('from_overrides', $resolver->get('stripe_secretkey'));
    }

    public function testScopedOverrideTakesPrecedenceOverGlobalOverride(): void
    {
        $resolver = new EnvConfigResolver([
            'STRIPE_SECRETKEY' => 'global_override',
            'STRIPE_SECRETKEY_BR' => 'br_override',
        ]);

        self::assertSame('br_override', $resolver->get('stripe_secretkey', 'br'));
    }

    public function testReturnsDefaultWhenAllSourcesEmpty(): void
    {
        $resolver = new EnvConfigResolver();

        self::assertSame('fallback', $resolver->get('missing_key', null, 'fallback'));
    }

    public function testHasReturnsFalseWhenValueAbsentOrEmpty(): void
    {
        $resolver = new EnvConfigResolver();
        self::assertFalse($resolver->has('missing_key'));

        $_ENV['STRIPE_SECRETKEY'] = '';
        self::assertFalse($resolver->has('stripe_secretkey'));

        $_ENV['STRIPE_SECRETKEY'] = 'value';
        self::assertTrue($resolver->has('stripe_secretkey'));
    }

    #[Test]
    public function theFirstSourceWinsAndTheOthersAreRemembered(): void
    {
        $_ENV['MFW_RETRIES_BR'] = '5';
        $_ENV['MFW_RETRIES'] = '6';
        $resolver = new EnvConfigResolver(['MFW_RETRIES' => '9']);

        try {
            self::assertSame('5', $resolver->get('mfw_retries', 'br'));
            self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'MFW_RETRIES_BR', [ConfigSource::File]), $resolver->origin('mfw_retries', 'br'));
            self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'MFW_RETRIES', [ConfigSource::File]), $resolver->origin('mfw_retries', 'pt'));
        } finally {
            unset($_ENV['MFW_RETRIES_BR'], $_ENV['MFW_RETRIES']);
        }

        self::assertEquals(new ConfigOrigin(ConfigSource::File, 'MFW_RETRIES'), $resolver->origin('mfw_retries'));
    }

    /**
     * @param array<string, string> $environment
     * @param array<string, string> $file
     */
    #[Test]
    #[DataProvider('whereTheValueIs')]
    public function theClosestValueWinsWhateverItsSource(array $environment, array $file, string $value, ConfigOrigin $origin): void
    {
        $before = $_ENV;
        $_ENV = $environment + $_ENV;

        try {
            $resolver = new EnvConfigResolver($file);

            self::assertSame($value, $resolver->get('mfw_retries', 'br', 'fallback'));
            self::assertEquals($origin, $resolver->origin('mfw_retries', 'br'));
        } finally {
            $_ENV = $before;
        }
    }

    /**
     * The four places of a value, and which one answers for the entity.
     *
     * @return iterable<string, array{array<string, string>, array<string, string>, string, ConfigOrigin}>
     */
    public static function whereTheValueIs(): iterable
    {
        $entity = 'MFW_RETRIES_BR';
        $general = 'MFW_RETRIES';

        yield 'everywhere' => [[$entity => '1', $general => '3'], [$entity => '2', $general => '4'], '1', new ConfigOrigin(ConfigSource::Environment, $entity, [ConfigSource::File])];

        yield 'entity in the file, general in the environment' => [[$general => '3'], [$entity => '2'], '2', new ConfigOrigin(ConfigSource::File, $entity, [ConfigSource::Environment])];

        yield 'entity in the file, general in the two' => [[$general => '3'], [$entity => '2', $general => '4'], '2', new ConfigOrigin(ConfigSource::File, $entity, [ConfigSource::Environment])];

        yield 'entity in the environment, general in the file' => [[$entity => '1'], [$general => '4'], '1', new ConfigOrigin(ConfigSource::Environment, $entity, [ConfigSource::File])];

        yield 'only the general one, in the two' => [[$general => '3'], [$general => '4'], '3', new ConfigOrigin(ConfigSource::Environment, $general, [ConfigSource::File])];

        yield 'a blank one of the entity' => [[$general => '3'], [$entity => ''], '3', new ConfigOrigin(ConfigSource::Environment, $general)];

        yield 'nowhere' => [[], [], 'fallback', new ConfigOrigin(ConfigSource::Default)];
    }

    #[Test]
    public function zeroIsAValueAndNotAnAbsence(): void
    {
        $_ENV['MFW_RETRIES'] = '0';
        $resolver = new EnvConfigResolver(['MFW_RETRIES' => '4', 'MFW_SANDBOX' => '0']);

        try {
            self::assertSame('0', $resolver->get('mfw_retries', null, '3'));
            self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'MFW_RETRIES', [ConfigSource::File]), $resolver->origin('mfw_retries'));
            self::assertTrue($resolver->has('mfw_retries'));
        } finally {
            unset($_ENV['MFW_RETRIES']);
        }

        self::assertSame('0', $resolver->get('mfw_sandbox', null, '1'));
        self::assertEquals(new ConfigOrigin(ConfigSource::File, 'MFW_SANDBOX'), $resolver->origin('mfw_sandbox'));
    }

    #[Test]
    public function aBlankValueLosesToTheNextSourceUnlessTheSettingAcceptsIt(): void
    {
        $_ENV['MFW_NOTE'] = '';
        $resolver = new EnvConfigResolver(['MFW_NOTE' => 'hello', 'MFW_BLANK' => '']);

        try {
            self::assertSame('hello', $resolver->get('mfw_note'));
            self::assertEquals(new ConfigOrigin(ConfigSource::File, 'MFW_NOTE'), $resolver->origin('mfw_note'));
            self::assertSame('', $resolver->get('mfw_note', null, 'x', true));
            self::assertEquals(new ConfigOrigin(ConfigSource::Environment, 'MFW_NOTE', [ConfigSource::File]), $resolver->origin('mfw_note', null, true));
        } finally {
            unset($_ENV['MFW_NOTE']);
        }

        self::assertSame('x', $resolver->get('mfw_blank', null, 'x'));
        self::assertSame('', $resolver->get('mfw_blank', null, 'x', true));
    }
}

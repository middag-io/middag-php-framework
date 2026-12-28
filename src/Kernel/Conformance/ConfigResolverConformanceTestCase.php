<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Enum\ConfigSource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The config resolver conformance kit (FW-024): every host that resolves
 * configuration through its own {@see ConfigResolverInterface} extends this
 * class and supplies a resolver plus a way to put a value in its store.
 *
 * `createResolver()` returns a resolver over the host's configuration;
 * `seed()` is called after it and writes one value the way the host's own
 * administrator or deployment would (an environment variable, a stored
 * setting). A clause uses a unique random key, so it never relies on an empty
 * store.
 *
 * @api
 */
abstract class ConfigResolverConformanceTestCase extends TestCase
{
    #[Test]
    final public function aMissingKeyGivesTheDefault(): void
    {
        $resolver = $this->createResolver();
        $key = $this->uniqueKey();

        $this->assertSame('', $resolver->get($key));
        $this->assertSame('fallback', $resolver->get($key, null, 'fallback'));
        $this->assertSame('fallback', $resolver->get($key, 'br', 'fallback'));
    }

    #[Test]
    final public function hasIsFalseForAMissingOrEmptyValue(): void
    {
        $resolver = $this->createResolver();
        $missing = $this->uniqueKey();
        $empty = $this->uniqueKey();

        $this->seed($empty, null, '');

        $this->assertFalse($resolver->has($missing));
        $this->assertFalse($resolver->has($empty));
        $this->assertSame('', $resolver->get($empty));
    }

    #[Test]
    final public function aSeededValueComesBackAsAString(): void
    {
        $resolver = $this->createResolver();
        $text = $this->uniqueKey();
        $number = $this->uniqueKey();

        $this->seed($text, null, 'a value');
        $this->seed($number, null, '42');

        $this->assertSame('a value', $resolver->get($text));
        $this->assertSame('42', $resolver->get($number));
        $this->assertTrue($resolver->has($text));
        $this->assertTrue($resolver->has($number));
    }

    #[Test]
    final public function aSeededValueWinsOverTheDefault(): void
    {
        $resolver = $this->createResolver();
        $key = $this->uniqueKey();

        $this->seed($key, null, 'stored');

        $this->assertSame('stored', $resolver->get($key, null, 'fallback'));
    }

    #[Test]
    final public function anEntityScopedValueDoesNotAnswerForTheGlobalKey(): void
    {
        $resolver = $this->createResolver();
        $key = $this->uniqueKey();

        $this->seed($key, 'br', 'scoped');

        $this->assertSame('scoped', $resolver->get($key, 'br'));
        $this->assertTrue($resolver->has($key, 'br'));
        $this->assertSame('fallback', $resolver->get($key, null, 'fallback'));
        $this->assertFalse($resolver->has($key));
    }

    #[Test]
    final public function aBlankValueGoesBackToTheDefault(): void
    {
        $resolver = $this->createResolver();
        $key = $this->uniqueKey();

        $this->seed($key, null, '');

        $this->assertSame('fallback', $resolver->get($key, null, 'fallback'));
        $this->assertSame(ConfigSource::Default, $resolver->origin($key)->source);
        $this->assertNull($resolver->origin($key)->name);
    }

    #[Test]
    final public function aBlankValueIsTheAnswerWhereTheSettingAcceptsOne(): void
    {
        $resolver = $this->createResolver();
        $blank = $this->uniqueKey();
        $missing = $this->uniqueKey();

        $this->seed($blank, null, '');

        $this->assertSame('', $resolver->get($blank, null, 'fallback', true));
        $this->assertNotSame(ConfigSource::Default, $resolver->origin($blank, null, true)->source);
        $this->assertSame('fallback', $resolver->get($missing, null, 'fallback', true));
        $this->assertSame(ConfigSource::Default, $resolver->origin($missing, null, true)->source);
    }

    #[Test]
    final public function theOriginNamesTheSourceAndNeverTheValue(): void
    {
        $resolver = $this->createResolver();
        $key = $this->uniqueKey();
        $value = 'secret-' . bin2hex(random_bytes(6));

        $this->seed($key, null, $value);
        $origin = $resolver->origin($key);

        $this->assertNotSame(ConfigSource::Default, $origin->source);
        $this->assertNotNull($origin->name);
        $this->assertStringContainsStringIgnoringCase($key, $origin->name);
        $this->assertStringNotContainsString($value, var_export($origin, true));
        $this->assertSame(ConfigSource::Default, $resolver->origin($this->uniqueKey())->source);
    }

    /**
     * A resolver over the host's configuration.
     */
    abstract protected function createResolver(): ConfigResolverInterface;

    /**
     * Store one value the way the host's own configuration would hold it.
     * An empty `$value` stores an empty value.
     */
    abstract protected function seed(string $key, ?string $entitySlug, string $value): void;

    private function uniqueKey(): string
    {
        return 'mfw_kit_' . bin2hex(random_bytes(6));
    }
}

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
 * setting). `createResolverWithTwoSources()` returns another resolver, for a key
 * that two sources hold. A clause uses a unique random key, so it never relies on an empty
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

    #[Test]
    final public function theOriginOfAnEntityIsTheOneOfItsOwnValue(): void
    {
        $resolver = $this->createResolver();
        $key = $this->uniqueKey();

        $this->seed($key, 'br', 'scoped');

        $origin = $resolver->origin($key, 'br');
        $this->assertNotSame(ConfigSource::Default, $origin->source);
        $this->assertNotNull($origin->name);
        $this->assertStringContainsStringIgnoringCase($key, $origin->name);
        $this->assertSame(ConfigSource::Default, $resolver->origin($key)->source, 'The value of an entity is not the origin of the global key.');

        $this->seed($key, null, 'global');

        $this->assertSame($origin->name, $resolver->origin($key, 'br')->name, 'The value of the entity still answers for it.');
        $this->assertNotSame($origin->name, $resolver->origin($key)->name, 'Two values have two names.');
    }

    #[Test]
    final public function theOriginNamesTheSourcesThatLost(): void
    {
        $key = $this->uniqueKey();
        $winner = 'winner-' . bin2hex(random_bytes(6));
        $loser = 'loser-' . bin2hex(random_bytes(6));
        $resolver = $this->createResolverWithTwoSources($key, $winner, $loser);

        if (!$resolver instanceof ConfigResolverInterface) {
            $resolver = $this->createResolver();
            $this->seed($key, null, $winner);
            $this->assertSame([], $resolver->origin($key)->overridden, 'A host with one source has nothing that lost.');

            return;
        }

        $origin = $resolver->origin($key);

        $this->assertSame($winner, $resolver->get($key));
        $this->assertNotSame(ConfigSource::Default, $origin->source);
        $this->assertNotSame([], $origin->overridden, 'Somebody who changes the value that lost has to see why nothing happens.');
        $this->assertNotContains(ConfigSource::Default, $origin->overridden, 'The default is not a source that held a value.');
        $this->assertStringNotContainsString($winner, var_export($origin, true));
        $this->assertStringNotContainsString($loser, var_export($origin, true));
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

    /**
     * A resolver over a configuration where two sources of the host hold a value
     * for the global key: `$winner` in the one that answers, and `$loser` in one
     * that is asked later. Null only for a host with a single source.
     */
    abstract protected function createResolverWithTwoSources(string $key, string $winner, string $loser): ?ConfigResolverInterface;

    private function uniqueKey(): string
    {
        return 'mfw_kit_' . bin2hex(random_bytes(6));
    }
}

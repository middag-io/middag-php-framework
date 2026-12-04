<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation\Conformance;

use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The translator conformance kit (FW-023, FW-024): every host that binds its own
 * Contracts {@see TranslatorInterface} (Moodle, WordPress) extends this class in
 * its own test suite and supplies the translator and one id its catalogue holds.
 *
 * It asserts that `trans()` honours `$locale` when given, that an unknown id
 * comes back as the formatted id (pipe plural by `%count%`, literal
 * placeholders), that `getLocale()` is not empty, and that `has()` (from
 * {@see TranslationProbeInterface}) is true for the known id and false for an
 * unknown one, including an id a host would echo back from its lookup.
 *
 * @api
 */
abstract class TranslatorConformanceTestCase extends TestCase
{
    #[Test]
    final public function transHonoursAnExplicitLocale(): void
    {
        $translator = $this->createTranslator();
        $known = $this->knownId();

        self::assertSame(
            $known['text'],
            $translator->trans($known['id'], [], $known['domain'], $translator->getLocale()),
        );

        $other = $this->otherLocale();

        if (null === $other) {
            return;
        }

        self::assertNotSame($known['text'], $other['text'], 'The other locale must carry another text.');
        self::assertSame($other['text'], $translator->trans($known['id'], [], $known['domain'], $other['locale']));
        // The locale is per call: the next call without one is back to the current locale.
        self::assertSame($known['text'], $translator->trans($known['id'], [], $known['domain']));
    }

    #[Test]
    final public function anUnknownIdComesBackAsTheFormattedId(): void
    {
        $translator = $this->createTranslator();
        $domain = $this->knownId()['domain'];

        self::assertSame('no.such.id.fw023', $translator->trans('no.such.id.fw023', [], $domain));
        self::assertSame('Hello Ada', $translator->trans('Hello %name%', ['%name%' => 'Ada'], $domain));
        self::assertSame('Value {{ value }}', $translator->trans('Value {{ value }}', [], $domain));
        self::assertSame('Value 7', $translator->trans('Value {{ value }}', ['{{ value }}' => '7'], $domain));
    }

    #[Test]
    final public function pluralsAreSelectedByTheCountParameter(): void
    {
        $translator = $this->createTranslator();
        $domain = $this->knownId()['domain'];
        $message = 'one apple|%count% apples';

        self::assertSame('one apple', $translator->trans($message, ['%count%' => 1], $domain, 'en'));
        self::assertSame('5 apples', $translator->trans($message, ['%count%' => 5], $domain, 'en'));
    }

    #[Test]
    final public function getLocaleIsNotEmpty(): void
    {
        self::assertNotSame('', $this->createTranslator()->getLocale());
    }

    #[Test]
    final public function hasIsTrueForTheKnownIdAndFalseForAnUnknownOne(): void
    {
        $translator = $this->createTranslator();
        $probe = $this->createProbe($translator);
        $known = $this->knownId();

        self::assertTrue($probe->has($known['id'], $known['domain'], $translator->getLocale()));
        self::assertTrue($probe->has($known['id'], $known['domain']));
        self::assertFalse($probe->has('no.such.id.fw023', $known['domain']));
        // A text that is the id itself is not a catalogue entry.
        self::assertFalse($probe->has('Hello %name%', $known['domain']));
    }

    #[Test]
    final public function hasHonoursTheLocale(): void
    {
        $other = $this->otherLocale();

        if (null === $other) {
            $this->addToAssertionCount(1);

            return;
        }

        $known = $this->knownId();
        $probe = $this->createProbe($this->createTranslator());

        self::assertTrue($probe->has($known['id'], $known['domain'], $other['locale']));
    }

    /**
     * The translator under test. Called once per test method.
     */
    abstract protected function createTranslator(): TranslatorInterface;

    /**
     * An id the host catalogue holds, its domain and its text in the translator's
     * current locale. The text has no placeholders.
     *
     * @return array{id: string, domain: ?string, text: string}
     */
    abstract protected function knownId(): array;

    /**
     * The probe of the translator. The default is the translator itself, which
     * is how a host translator implements it; the standalone default pairs a
     * separate probe with Symfony's `Translator` and overrides this hook.
     */
    protected function createProbe(TranslatorInterface $translator): TranslationProbeInterface
    {
        self::assertInstanceOf(TranslationProbeInterface::class, $translator, 'A host translator implements TranslationProbeInterface.');

        return $translator;
    }

    /**
     * A second locale in which the known id has another text. A host without one
     * returns null and the locale clause is checked only against the current
     * locale.
     *
     * @return null|array{locale: string, text: string}
     */
    protected function otherLocale(): ?array
    {
        return null;
    }
}

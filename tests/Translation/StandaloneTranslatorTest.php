<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Translation;

use Middag\Framework\Translation\StandaloneTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

/**
 * @internal
 */
#[CoversClass(StandaloneTranslator::class)]
final class StandaloneTranslatorTest extends TestCase
{
    #[Test]
    public function isSymfonysTranslatorWithLocaleEn(): void
    {
        $translator = StandaloneTranslator::create();

        self::assertInstanceOf(Translator::class, $translator);
        self::assertSame('en', $translator->getLocale());
        self::assertSame(['en'], $translator->getFallbackLocales());
    }

    #[Test]
    public function loadsTheValidatorCataloguesInTheValidatorsDomain(): void
    {
        $translator = StandaloneTranslator::create();

        $german = $translator->trans('This value should not be blank.', [], 'validators', 'de');
        $portuguese = $translator->trans('This value should not be blank.', [], 'validators', 'pt_BR');

        self::assertNotSame('This value should not be blank.', $german);
        self::assertNotSame('This value should not be blank.', $portuguese);
        self::assertNotSame($german, $portuguese);
    }

    #[Test]
    public function fallsBackToEnglishForALocaleWithoutACatalogue(): void
    {
        $translator = StandaloneTranslator::create();

        self::assertSame(
            'This value should not be blank.',
            $translator->trans('This value should not be blank.', [], 'validators', 'xx'),
        );
    }

    #[Test]
    public function aLocaleOtherThanEnCanBeTheDefault(): void
    {
        $translator = StandaloneTranslator::create('pt_BR');

        self::assertSame('pt_BR', $translator->getLocale());
        self::assertNotSame('This value should not be blank.', $translator->trans('This value should not be blank.', [], 'validators'));
    }
}

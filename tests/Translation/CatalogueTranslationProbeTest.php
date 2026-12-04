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

use Middag\Framework\Translation\CatalogueTranslationProbe;
use Middag\Framework\Translation\StandaloneTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * @internal
 */
#[CoversClass(CatalogueTranslationProbe::class)]
final class CatalogueTranslationProbeTest extends TestCase
{
    #[Test]
    public function isTrueForAnIdTheCatalogueHoldsEvenWhenTargetEqualsSource(): void
    {
        $probe = StandaloneTranslator::probe(StandaloneTranslator::create());

        // validators.en.xlf holds this entry with target equal to source.
        self::assertTrue($probe->has('This value should not be blank.', 'validators'));
        self::assertTrue($probe->has('This value should not be blank.', 'validators', 'pt_BR'));
    }

    #[Test]
    public function isFalseForAMissingId(): void
    {
        $probe = StandaloneTranslator::probe(StandaloneTranslator::create());

        self::assertFalse($probe->has('validation.not_blank', 'validators'));
        self::assertFalse($probe->has('This value should not be blank.', 'messages'));
        self::assertFalse($probe->has('This value should not be blank.'));
    }

    #[Test]
    public function looksInTheFallbackCatalogueAndTheMessagesDomainByDefault(): void
    {
        $translator = new Translator('pt_BR');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['only.en' => 'English'], 'en');

        $probe = new CatalogueTranslationProbe($translator);

        self::assertTrue($probe->has('only.en'));
        self::assertTrue($probe->has('only.en', null, 'pt_BR'));
        self::assertFalse($probe->has('only.en', 'validators'));
    }
}

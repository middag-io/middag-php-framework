<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Translation\Conformance\TranslatorConformanceTestCase;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use ReflectionClass;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The translator conformance kit run against the framework defaults: Symfony's
 * Translator with the Validator catalogues and the catalogue probe.
 *
 * @internal
 */
#[CoversNothing]
final class TranslatorDefaultsTest extends TranslatorConformanceTestCase
{
    private const string ID = 'This value should not be blank.';

    protected function createTranslator(): TranslatorInterface
    {
        return StandaloneTranslator::create();
    }

    protected function createProbe(TranslatorInterface $translator): TranslationProbeInterface
    {
        $this->assertInstanceOf(Translator::class, $translator);

        return StandaloneTranslator::probe($translator);
    }

    protected function knownId(): array
    {
        return ['id' => self::ID, 'domain' => 'validators', 'text' => self::ID];
    }

    protected function otherLocale(): array
    {
        $file = dirname((string) (new ReflectionClass(Validation::class))->getFileName()) . '/Resources/translations/validators.pt_BR.xlf';
        $text = (new XliffFileLoader())->load($file, 'pt_BR', 'validators')->get(self::ID, 'validators');

        return ['locale' => 'pt_BR', 'text' => $text];
    }
}

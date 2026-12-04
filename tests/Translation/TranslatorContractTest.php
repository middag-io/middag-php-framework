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
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * @internal
 */
#[CoversClass(StandaloneTranslator::class)]
final class TranslatorContractTest extends TestCase
{
    #[Test]
    public function transWithAnExplicitLocaleChangesTheString(): void
    {
        $translator = StandaloneTranslator::create();
        $id = 'This value should not be blank.';

        $default = $translator->trans($id, [], 'validators');
        $other = $translator->trans($id, [], 'validators', 'fr');

        self::assertSame($id, $default);
        self::assertNotSame($default, $other);
        // The explicit locale does not stick.
        self::assertSame($id, $translator->trans($id, [], 'validators'));
        self::assertSame('en', $translator->getLocale());
    }

    #[Test]
    public function hasDelegatesToTheCatalogueOfTheTranslator(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());

        $probe = StandaloneTranslator::probe($translator);

        self::assertFalse($probe->has('added.later', 'app'));

        $translator->addResource('array', ['added.later' => 'Now here'], 'en', 'app');

        self::assertTrue($probe->has('added.later', 'app'));
        self::assertFalse($probe->has('added.later', 'app', 'fr'));
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation;

use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The default text of a validation message is used when the probe says the
 * catalogue lacks the id, or the translator has no probe at all.
 *
 * @internal
 */
#[CoversClass(ValidationErrorSerializer::class)]
final class ValidationErrorBagFallbackTest extends TestCase
{
    #[Test]
    public function usesTheDefaultTextWhenHasIsFalse(): void
    {
        $translator = new class implements TranslatorInterface, TranslationProbeInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'TRANSLATED';
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return false;
            }
        };

        $out = (new ValidationErrorSerializer($translator))->serialize([
            'name' => new MessageWithDefault('validation.not_blank', 'validators', [], 'Default text.'),
        ]);

        self::assertSame('Default text.', $out['name']['message']);
    }

    #[Test]
    public function usesTheDefaultTextWhenTheTranslatorHasNoProbe(): void
    {
        $translator = new class implements TranslatorInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'TRANSLATED';
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };

        $out = (new ValidationErrorSerializer($translator))->serialize([
            'name' => new MessageWithDefault('validation.not_blank', 'validators', [], 'Default text.'),
        ]);

        self::assertSame('Default text.', $out['name']['message']);
    }

    #[Test]
    public function aSeparateProbeIsAskedBeforeTheTranslator(): void
    {
        $translator = new class implements TranslatorInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'TRANSLATED';
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
        $probe = new class implements TranslationProbeInterface {
            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return 'validators' === $domain;
            }
        };

        $out = (new ValidationErrorSerializer($translator, $probe))->serialize([
            'name' => new MessageWithDefault('validation.not_blank', 'validators', [], 'Default text.'),
            'other' => new MessageWithDefault('validation.not_blank', 'messages', [], 'Default text.'),
        ]);

        self::assertSame('TRANSLATED', $out['name']['message']);
        self::assertSame('Default text.', $out['other']['message']);
    }

    #[Test]
    public function aSymfonyTranslatableMessageUsesItsIdAsTheFallbackText(): void
    {
        $out = ValidationErrorSerializer::standalone()->serialize([
            'name' => new TranslatableMessage('custom.id', ['a' => 1], 'app'),
            'known' => new TranslatableMessage('This value should not be blank.', [], 'validators'),
        ]);

        self::assertSame(['message' => 'custom.id', 'key' => 'custom.id', 'domain' => 'app', 'params' => ['a' => 1]], $out['name']);
        self::assertSame('This value should not be blank.', $out['known']['message']);
        self::assertSame('validators', $out['known']['domain']);
    }
}

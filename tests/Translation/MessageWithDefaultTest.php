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

use Middag\Framework\Translation\MessageWithDefault;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(MessageWithDefault::class)]
final class MessageWithDefaultTest extends TestCase
{
    #[Test]
    public function serializesKeyAndDomainAlwaysOmittingEmptyParamsAndNullDefault(): void
    {
        $message = new MessageWithDefault('validation.not_blank', 'validators');

        self::assertSame(['key' => 'validation.not_blank', 'domain' => 'validators'], $message->jsonSerialize());
    }

    #[Test]
    public function serializesParamsAndDefaultMessageWhenPresent(): void
    {
        $message = MessageWithDefault::of('validation.type', 'validators', ['type' => 'numeric'], 'This value should be of type numeric.');

        self::assertSame([
            'key' => 'validation.type',
            'domain' => 'validators',
            'params' => ['type' => 'numeric'],
            'defaultMessage' => 'This value should be of type numeric.',
        ], $message->jsonSerialize());
    }

    #[Test]
    public function isNotSymfonysTranslatableMessage(): void
    {
        self::assertInstanceOf(TranslatableInterface::class, new MessageWithDefault('k'));
    }

    #[Test]
    public function transForwardsToTheSymfonyTranslator(): void
    {
        $translator = new class implements TranslatorInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return sprintf('%s|%s|%s', (string) $id, $domain ?? '', $parameters['type'] ?? '');
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };

        $message = MessageWithDefault::of('validation.type', 'validators', ['type' => 'numeric']);

        self::assertSame('validation.type|validators|numeric', $message->trans($translator));
    }
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FieldMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Validation;

/**
 * FW-023: a password field refuses a value over the hasher's limit with a
 * violation (422) instead of letting it reach the hasher, which throws.
 *
 * The limit belongs to the password type, so it holds on any password field,
 * with or without a `maxLength` of its own, and it counts bytes because the
 * hasher counts bytes.
 *
 * @internal
 */
#[CoversClass(ServerConstraints::class)]
#[CoversClass(FormValidator::class)]
final class FormPasswordLimitTest extends TestCase
{
    #[Test]
    public function aPasswordAtTheLimitIsAccepted(): void
    {
        $atLimit = str_repeat('a', PasswordHasherInterface::MAX_PASSWORD_LENGTH);

        self::assertSame([], $this->validate(['secret' => $atLimit]));
    }

    #[Test]
    public function aPasswordOverTheLimitIsAViolationAndNotAnException(): void
    {
        $tooLong = str_repeat('a', PasswordHasherInterface::MAX_PASSWORD_LENGTH + 1);

        $message = $this->validate(['secret' => $tooLong])['secret'] ?? null;

        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertSame('validation.length.too_long', $message->key);
        self::assertSame(PasswordHasherInterface::MAX_PASSWORD_LENGTH, $message->params['limit'] ?? null);
    }

    #[Test]
    public function theLimitCountsBytesBecauseTheHasherCountsBytes(): void
    {
        // 2049 x "é": 2049 codepoints, 4098 bytes. Under the limit counted in
        // characters, over it counted in bytes — and the hasher counts bytes.
        $multibyte = str_repeat('é', 2049);

        self::assertLessThan(PasswordHasherInterface::MAX_PASSWORD_LENGTH, mb_strlen($multibyte));
        self::assertGreaterThan(PasswordHasherInterface::MAX_PASSWORD_LENGTH, strlen($multibyte));

        $message = $this->validate(['secret' => $multibyte])['secret'] ?? null;

        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertSame('validation.length.too_long', $message->key);

        // Without the violation this very value reaches the hasher and throws.
        $this->expectException(InvalidPasswordException::class);
        (new NativePasswordHasher(cost: 4))->hash($multibyte);
    }

    #[Test]
    public function theFieldKeepsItsOwnShorterMaximum(): void
    {
        $field = FieldFactory::password('secret')->max(8);

        self::assertSame([], $this->validate(['secret' => '12345678'], $field));

        $message = $this->validate(['secret' => '123456789'], $field)['secret'] ?? null;

        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertSame('validation.length.too_long', $message->key);
        self::assertSame(8, $message->params['limit'] ?? null);
    }

    #[Test]
    public function aNonScalarPasswordStillFailsOnItsTypeAndNotOnItsLength(): void
    {
        $message = $this->validate(['secret' => ['a']])['secret'] ?? null;

        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertSame('validation.type', $message->key);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, FieldMessage|list<FieldMessage>>
     */
    private function validate(array $values, ?object $field = null): array
    {
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        return $validator->validate([$field ?? FieldFactory::password('secret')], $values);
    }
}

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

use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Http\Validation\ContainerConstraintValidatorFactory;
use Middag\Framework\Http\Validation\VisibleTextNotBlankValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A required text made only of spaces is refused on an object, and the text
 * itself is not changed.
 *
 * @internal
 */
#[CoversClass(VisibleTextNotBlankValidator::class)]
#[CoversClass(ContainerConstraintValidatorFactory::class)]
final class VisibleTextNotBlankValidatorTest extends TestCase
{
    #[Test]
    #[DataProvider('names')]
    public function aRequiredTextWithOnlySpacesIsRefused(string $name, bool $accepted): void
    {
        $dto = new class($name) {
            public function __construct(#[Assert\NotBlank] public string $name) {}
        };

        self::assertSame($accepted ? 0 : 1, count(RequestSerializerDefinitions::createValidator()->validate($dto)));
        self::assertSame($name, $dto->name);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function names(): iterable
    {
        yield 'spaces' => ['   ', false];

        yield 'a tab and a line' => ["\t\n", false];

        yield 'a space that does not break' => ["\u{A0}", false];

        yield 'empty' => ['', false];

        yield 'a name with spaces around' => [' Ana ', true];

        yield 'zero' => ['0', true];
    }

    #[Test]
    public function whatIsNotARequiredTextOfAnObjectDoesNotChange(): void
    {
        $dto = new class {
            #[Assert\NotBlank]
            public string $password = '   ';

            #[Assert\NotBlank]
            public string $currentPassword = '   ';

            #[Assert\NotBlank(normalizer: 'strval')]
            public string $own = '   ';

            #[Assert\Length(max: 10)]
            public string $optional = '   ';
        };

        $validator = RequestSerializerDefinitions::createValidator();

        self::assertCount(0, $validator->validate($dto));
        self::assertCount(0, $validator->validate('   ', [new Assert\NotBlank()]));
    }
}

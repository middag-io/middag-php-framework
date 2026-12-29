<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation\App\src;

use DateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The schema `person` of the cases, read from a body. A property with no first
 * value stays with none when nobody sends it, and so it is not null.
 *
 * @immutable
 */
final class Person
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 10)]
    public ?string $name;

    #[Assert\GreaterThanOrEqual(0)]
    #[Assert\LessThanOrEqual(150)]
    public ?int $age;

    public ?bool $active;

    public ?DateTimeImmutable $born;

    #[Assert\Choice(choices: ['student', 'teacher'])]
    public ?string $role;

    #[Assert\Length(max: 4096)]
    public ?string $password;
}

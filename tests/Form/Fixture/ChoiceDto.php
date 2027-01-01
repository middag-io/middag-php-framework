<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use Middag\Framework\Form\Attribute\Field;
use Middag\Ui\Shared\Enum\FieldType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO with every way a select has to declare its list, and one with no list.
 */
final class ChoiceDto
{
    #[Field(type: FieldType::Select)]
    public ?TicketStatus $status = null;

    #[Field(type: FieldType::Select)]
    public ?TicketLevel $level = null;

    #[Field(type: FieldType::Select)]
    #[Assert\Choice(choices: [TicketStatus::Open])]
    public ?TicketStatus $narrow = null;

    #[Field(type: FieldType::Select)]
    #[Assert\Choice(callback: [TicketStatus::class, 'cases'])]
    public ?TicketStatus $anyCase = null;

    #[Field(type: FieldType::Select)]
    #[Colour]
    public ?string $colour = null;

    #[Field(type: FieldType::Select)]
    #[Assert\Sequentially([new Assert\NotBlank(allowNull: true), new Assert\Choice(choices: ['small', 'large'])])]
    public ?string $size = null;

    #[Field(type: FieldType::Select)]
    #[Assert\Choice(callback: 'owners')]
    public ?string $owner = null;

    #[Field(type: FieldType::Select)]
    #[Assert\Sequentially([new Assert\Choice(callback: 'shapes')])]
    public ?string $shape = null;

    #[Field(type: FieldType::Select)]
    public ?string $loose = null;

    /**
     * @return list<string>
     */
    public function owners(): array
    {
        return ['ada', 'bob'];
    }

    /**
     * @return list<string>
     */
    public static function shapes(): array
    {
        return ['round', 'square'];
    }
}

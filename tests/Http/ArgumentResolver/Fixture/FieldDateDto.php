<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use DateTimeImmutable;
use Middag\Framework\Form\Attribute\Field;
use Middag\Ui\Shared\Enum\FieldType;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

/**
 * A DTO that is also a form: its `#[Field]` date properties are human input,
 * the plain one is machine input, and the one with a declared format keeps
 * Symfony's parsing of that format.
 */
final class FieldDateDto
{
    #[Field(type: FieldType::DateTime)]
    public ?DateTimeImmutable $startsAt = null;

    #[Field(type: FieldType::DateTime)]
    #[Context(denormalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'd/m/Y H:i'])]
    public ?DateTimeImmutable $legacyAt = null;

    public ?DateTimeImmutable $syncedAt = null;
}

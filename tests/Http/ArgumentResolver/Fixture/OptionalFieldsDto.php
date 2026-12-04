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
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Optional fields as an HTML form posts them empty (FW-019 "Empty strings").
 */
final class OptionalFieldsDto
{
    public function __construct(
        public ?string $nickname = null,
        public ?int $age = null,
        public ?float $score = null,
        #[Context(denormalizationContext: [DateTimeNormalizer::FORMAT_KEY => '!Y-m-d'])]
        public ?DateTimeImmutable $startsOn = null,
        #[Assert\AtLeastOneOf([new Assert\Blank(), new Assert\Length(min: 3)])]
        public ?string $handle = null,
    ) {}
}

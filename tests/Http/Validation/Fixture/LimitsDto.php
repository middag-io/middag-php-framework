<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation\Fixture;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * One property for each way of saying a limit, and for each shape of an input.
 */
final class LimitsDto
{
    /**
     * @param null|array<array-key, mixed> $tags
     * @param null|array<array-key, mixed> $manyTags
     * @param null|array<array-key, mixed> $longTags
     * @param null|array<array-key, mixed> $address
     * @param null|array<array-key, mixed> $settings
     */
    public function __construct(
        public ?string $fullTitle = null,
        #[Assert\Length(max: 20_000)]
        public ?string $body = null,
        #[Assert\Length(max: PHP_INT_MAX)]
        public ?string $free = null,
        #[Assert\Length(min: 2)]
        public ?string $short = null,
        #[Assert\Sequentially([new Assert\Type('string'), new Assert\Length(max: 20_000)])]
        public ?string $inside = null,
        public ?array $tags = null,
        #[Assert\Count(max: 1_500)]
        public ?array $manyTags = null,
        #[Assert\All([new Assert\Length(max: 20_000)])]
        public ?array $longTags = null,
        #[Assert\Collection(fields: ['street' => new Assert\Length(max: 20_000)], allowExtraFields: true)]
        public ?array $address = null,
        public ?array $settings = null,
        public ?self $child = null,
        public ?LimitsKind $kind = null,
    ) {}
}

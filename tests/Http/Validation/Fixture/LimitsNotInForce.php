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
 * Limits that are declared and do not run, or that another rule makes void.
 */
final class LimitsNotInForce
{
    /** @var list<self> */
    public array $others = [];

    public static int $runs = 0;

    /**
     * @param list<string> $groupedTags
     * @param list<string> $checked
     */
    public function __construct(
        #[Assert\Length(max: 20, groups: ['draft'])]
        public string $grouped = '',
        #[Assert\When('false', [new Assert\Length(max: 20)])]
        public string $conditional = '',
        #[Assert\AtLeastOneOf([new Assert\Length(max: 20), new Assert\Type('string')])]
        public string $alternative = '',
        #[Assert\Count(max: 20, groups: ['draft'])]
        public array $groupedTags = [],
        #[Assert\All([new Assert\Callback([self::class, 'count'])])]
        public array $checked = [],
        #[Assert\NotBlank]
        public string $name = 'a',
    ) {}

    public static function count(): void
    {
        ++self::$runs;
    }
}

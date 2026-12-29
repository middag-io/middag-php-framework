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

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The schema `contract` of the cases, read from a body.
 *
 * @immutable
 */
final class Contract
{
    #[Assert\NotBlank]
    public ?string $title;

    #[Assert\NotNull]
    #[Assert\Valid]
    public ?Address $address;

    /** @var null|list<string> */
    #[Assert\Count(max: 3)]
    #[Assert\All([new Assert\Length(max: 5)])]
    public ?array $tags;
}

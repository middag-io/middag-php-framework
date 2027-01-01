<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Read with `allow_extra_attributes: false`.
 */
final class StrictDto
{
    #[Assert\NotBlank]
    public string $fullName = '';

    public int $age = 0;

    public ?StrictAddress $address = null;

    /** @var list<StrictAddress> */
    public array $past = [];
}

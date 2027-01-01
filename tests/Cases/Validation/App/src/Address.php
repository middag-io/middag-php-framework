<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation\App\src;

use Symfony\Component\Validator\Constraints as Assert;

/** @immutable */
final class Address
{
    #[Assert\NotBlank]
    public ?string $city;

    #[Assert\Length(max: 8)]
    public ?string $zip;
}

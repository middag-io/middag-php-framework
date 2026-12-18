<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\RequestInput;

use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * A request DTO with a camelCase property, a renamed one and a date.
 *
 * @internal
 */
final class SignupDto
{
    public string $fullName = '';

    #[SerializedName('mail')]
    public string $emailAddress = '';

    public int $seatCount = 0;

    public ?DateTimeImmutable $startsOn = null;
}

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO fixture for the Symfony serializer attributes on the `#[MapRequestPayload]`
 * path: a renamed field, an ignored field, dates, a Uuid and an indexed list.
 *
 * @internal
 */
final class SerializedTicketDto
{
    #[SerializedName('title')]
    #[Assert\NotBlank]
    public string $subject = '';

    #[Ignore]
    public string $role = 'requester';

    public ?DateTimeImmutable $dueAt = null;

    public ?Uuid $reference = null;

    public ?SerializedPayment $payment = null;

    /** @var list<string> */
    #[Assert\All([new Assert\NotBlank()])]
    public array $tags = [];
}

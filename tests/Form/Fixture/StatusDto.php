<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use Middag\Framework\Form\Attribute\Field;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO whose #[Field] takes its choices from a static method of the class.
 */
final class StatusDto
{
    #[Field]
    #[Assert\Choice(callback: 'statuses')]
    public string $status = '';

    /**
     * @return list<string>
     */
    public static function statuses(): array
    {
        return ['open', 'closed'];
    }
}

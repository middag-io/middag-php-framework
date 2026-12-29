<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Symfony\Component\Validator\Constraints\NotBlank;

final readonly class NameInput
{
    public function __construct(#[NotBlank] public string $name) {}
}

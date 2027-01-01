<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use Attribute;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A rule of an application that holds a list.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Colour extends Assert\Compound
{
    protected function getConstraints(array $options): array
    {
        return [new Assert\Choice(choices: ['red', 'blue'])];
    }
}

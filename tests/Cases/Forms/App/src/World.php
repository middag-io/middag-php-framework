<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms\App\src;

use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;

/** What the case says of the application. */
final class World
{
    /** @var array<string, string> course => customer */
    public static array $courses = [];

    /** The customer of the person who sends the form. */
    public static string $customer = 'none';

    /** The condition of a step, and the field that it reads. */
    public static ?Condition $condition = null;

    public static ?FieldInterface $read = null;
}

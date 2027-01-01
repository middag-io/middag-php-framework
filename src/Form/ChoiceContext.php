<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use InvalidArgumentException;

/**
 * Who asks a list of choices: the field, what the list is limited to, and what
 * the record already holds.
 *
 * The server builds it. Nothing in it comes from the request as it is: the
 * scope and the saved values are told by the code of the form.
 *
 * @api
 */
final readonly class ChoiceContext
{
    /**
     * @param string                    $field the name of the field that asks
     * @param array<string, int|string> $scope what the list is limited to, such as the school
     * @param list<int|string>          $saved what the record already holds, told by the server
     */
    public function __construct(
        public string $field,
        public array $scope = [],
        public array $saved = [],
    ) {
        if ('' === $field) {
            throw new InvalidArgumentException('A choice context names the field that asks.');
        }
    }
}

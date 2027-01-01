<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Contract;

use InvalidArgumentException;
use Middag\Framework\Form\ChoiceContext;

/**
 * The options of a field that chooses a record, such as an entity picker.
 *
 * Both methods answer what **this person** may choose **in this field**: the
 * permission of the person and the scope of the context, together. A source
 * reads the person from its own dependencies.
 *
 * A source that does not know a key of the scope refuses, and never ignores
 * it: ignoring it would answer with the whole list.
 *
 * @api
 */
interface EntitySourceInterface
{
    /**
     * The options that match a search term, for the list the person sees.
     *
     * @return array<int, array{value: mixed, label: string}>
     *
     * @throws InvalidArgumentException when the scope has a key this source does not know
     */
    public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array;

    /**
     * Which of these values may be chosen. Filter by the values received and by
     * the scope; there is no limit of results.
     *
     * Only the values that may be chosen come back, with `allowed: true`. A
     * value that may not is left out, exactly as one that does not exist. One
     * exception: a value in `ChoiceContext::$saved` that may not be chosen any
     * more comes back with `allowed: false` when the person may still read its
     * name, so that the screen can show it.
     *
     * @param list<int|string> $values
     *
     * @return array<int, array{value: mixed, label: string, allowed: bool}>
     *
     * @throws InvalidArgumentException when the scope has a key this source does not know
     */
    public function choosable(ChoiceContext $context, array $values): array;
}

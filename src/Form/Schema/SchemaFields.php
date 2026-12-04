<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Schema;

use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Form\Contract\FieldInterface;

/**
 * Flattens a form schema (fields and nested layout elements) into its fields.
 *
 * @internal
 */
final class SchemaFields
{
    private function __construct() {}

    /**
     * @param array<int, FieldInterface|LayoutElementInterface> $items
     *
     * @return list<FieldInterface>
     */
    public static function flatten(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            if ($item instanceof FieldInterface) {
                $out[] = $item;
            } elseif ($item instanceof LayoutElementInterface) {
                array_push($out, ...self::flatten($item->children()));
            }
        }

        return $out;
    }
}

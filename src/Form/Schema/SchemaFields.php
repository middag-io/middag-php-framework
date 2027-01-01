<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
    /** Names that a page sends for itself, so no field may have them. */
    public const array RESERVED_NAMES = ['id', 'submit', 'cancel', 'save', '_token'];

    private function __construct() {}

    /**
     * The names in a submission that the schema does not have. What the page
     * sends for itself is not one of them: a reserved name, or one that begins
     * with an underscore, which no field can have.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $values
     *
     * @return list<string>
     */
    public static function unknownNames(array $schema, array $values): array
    {
        $known = [...self::RESERVED_NAMES, ...array_map(static fn (FieldInterface $field): string => $field->name(), self::flatten($schema))];

        return array_values(array_filter(
            array_map(strval(...), array_keys($values)),
            static fn (string $name): bool => !str_starts_with($name, '_') && !in_array($name, $known, true),
        ));
    }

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

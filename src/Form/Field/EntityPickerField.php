<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Field;

use InvalidArgumentException;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\FormValidator;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Async entity picker (autocomplete search against a registered source).
 *
 * The server checks the chosen value against the source ({@see FormValidator}).
 * A picker with no registered source accepts no value.
 *
 * @api — obtain instances through the FieldFactory
 */
final class EntityPickerField extends AbstractField
{
    /**
     * Registered source identifier (e.g. 'mycomponent/users'), the key it has in
     * the {@see EntitySourceRegistry}.
     */
    public function source(string $source): static
    {
        $this->attributes['source'] = $source;
        $this->attributes['source_key'] = $source;

        return $this;
    }

    /**
     * What the list is limited to, such as the school of the page:
     * `scope(['school' => $schoolId])`. The form sets it, from the record or the
     * route it has already checked. It never goes to the browser, and never
     * comes from it.
     *
     * @param array<string, int|string> $scope
     *
     * @throws InvalidArgumentException when a key is not a name or a value is not an id: a limit that is missing must not read as "no limit"
     */
    public function scope(array $scope): static
    {
        foreach ($scope as $key => $value) {
            // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanAnd.alwaysTrue (the shape is only a docblock)
            if (is_string($key) && $key !== '' && (is_int($value) || (is_string($value) && $value !== ''))) {
                continue;
            }

            throw new InvalidArgumentException(sprintf('The scope of the field "%s" takes names with an int or a string that is not empty.', $this->name));
        }

        $this->attributes['scope'] = $scope;

        return $this;
    }

    /**
     * What the record already holds in this field. The form reads it from the
     * record, never from the request, and the source receives it in
     * `ChoiceContext::$saved`, so it can still give the name of a value that may
     * not be chosen any more, marked as not allowed.
     *
     * It does not make the value acceptable: the form refuses one that is not
     * allowed any more, also when the person did not change it. A null is left
     * out.
     */
    public function saved(int|string|null ...$values): static
    {
        $this->attributes['saved'] = array_values(array_filter($values, static fn (int|string|null $value): bool => $value !== null));

        return $this;
    }

    /**
     * Entity type key (resolved via EntityTypeRegistry).
     * Produces a default source from the type's entity class when no source_key is set.
     */
    public function typeKey(string $typeKey): static
    {
        $this->attributes['type_key'] = $typeKey;

        return $this;
    }

    /**
     * Entity field name used as display label in suggestions.
     */
    public function displayField(string $field): static
    {
        $this->attributes['display_field'] = $field;

        return $this;
    }

    /**
     * Entity field name used as the submitted value.
     */
    public function valueField(string $field): static
    {
        $this->attributes['value_field'] = $field;

        return $this;
    }

    /**
     * Async search endpoint URL the client autocompletes against.
     *
     * The {@see self::source()} key resolves entity data server-side; this URL is
     * what the client field fetches (with a `q` query param) for live search. The
     * host owns its routes, so the URL is supplied here rather than derived from
     * the source key. Without it the picker stays sync (static options only).
     *
     * The endpoint answers with {@see EntitySourceRegistry::searchField()}, which
     * reads the scope from the form again. A scope in the query of this URL is
     * what the browser says, not what the server decided.
     */
    public function autocompleteHref(string $href): static
    {
        $this->attributes['autocomplete_href'] = $href;

        return $this;
    }

    /**
     * Minimum characters typed before the async search fires (client default: 2).
     */
    public function minChars(int $chars): static
    {
        $this->attributes['autocomplete_min_chars'] = $chars;

        return $this;
    }

    /**
     * The most items the list may have. Without it the limit is 1,000.
     */
    public function maxItems(int $value): static
    {
        $this->attributes['max_items'] = $value;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::EntityPicker;
    }
}

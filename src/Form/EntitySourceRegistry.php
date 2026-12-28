<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use Middag\Framework\Form\Contract\EntitySourceInterface;
use Middag\Framework\Form\Schema\ChoiceDeclaration;
use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Form\Contract\FieldInterface;
use RuntimeException;

/**
 * Registry of named entity sources for autocomplete/picker fields.
 *
 * The OSS default holder for {@see EntitySourceInterface}: a consumer wires its
 * own source implementations with {@see self::register()} and answers its
 * autocomplete endpoint with {@see self::searchField()}. The form validator asks
 * {@see self::choosable()} for each value that arrives. The sources
 * themselves are application/host-specific (they implement the contract); this
 * holder is generic plumbing and ships in the framework so every consumer —
 * standalone apps, host adapters, and downstream packages alike — shares one
 * registry instead of reinventing it.
 *
 * @api
 */
final class EntitySourceRegistry
{
    /** @var array<string, EntitySourceInterface> */
    private array $sources = [];

    public function register(string $key, EntitySourceInterface $source): void
    {
        $this->sources[$key] = $source;
    }

    /**
     * The options that match a search term. The context is built on the server;
     * for a field of a form, {@see self::searchField()} builds it.
     *
     * @return array<int, array{value: mixed, label: string}>
     */
    public function resolve(string $key, ChoiceContext $context, string $search = '', int $limit = 20): array
    {
        return $this->source($key)->resolve($context, $search, $limit);
    }

    /**
     * Which of these values may be chosen in this context.
     *
     * @param list<int|string> $values
     *
     * @return array<int, array{value: mixed, label: string, allowed: bool}>
     */
    public function choosable(string $key, ChoiceContext $context, array $values): array
    {
        return $this->source($key)->choosable($context, $values);
    }

    /**
     * Answer the search endpoint of one field of a form. The source, the scope
     * and the saved values are read from the schema, which the server builds
     * again for this request, and only the search term comes from the browser:
     * `$sources->searchField($form->schema(), 'student_id', $q)`.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     *
     * @return array<int, array{value: mixed, label: string}>
     *
     * @throws RuntimeException when the schema has no such field, or the field has no registered source
     */
    public function searchField(array $schema, string $field, string $search = '', int $limit = 20): array
    {
        foreach (SchemaFields::flatten($schema) as $candidate) {
            if ($candidate->name() !== $field) {
                continue;
            }

            $definition = $candidate->toDefinition();
            $key = ChoiceDeclaration::sourceKey($definition);

            if ($key === null) {
                throw new RuntimeException(sprintf('The field "%s" names no entity source.', $field));
            }

            return $this->resolve($key, ChoiceDeclaration::context($definition), $search, $limit);
        }

        throw new RuntimeException(sprintf('The form has no field "%s".', $field));
    }

    public function has(string $key): bool
    {
        return isset($this->sources[$key]);
    }

    private function source(string $key): EntitySourceInterface
    {
        return $this->sources[$key] ?? throw new RuntimeException('Entity source not registered: ' . $key);
    }
}

---
title: 'The renderer seam lives in ui; host widgets only in adapters'
status: accepted
date: 2026-04-13
last-updated: 2026-12-04
lang: en
domains: [framework, forms]
deciders: [leadership]
decision: 'Render targets implement the ui renderer interface over a closed, versioned field vocabulary; host widgets exist only in adapters.'
related: [FW-003, FW-015, FW-019, middag-php-ui:UI-001]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/form-field-catalog-and-anti-corruption.md]
---

# FW-004: The renderer seam lives in ui; host widgets only in adapters

## Context

A form schema renders to more than one target: a host's native form widgets and an SPA payload. Three forces shape where the seam goes:

- Host widget types must not leak into code that has to stay host-agnostic.
- The shape a renderer emits is part of the UI wire contract, which belongs to ui.
- Without a fixed, versioned field vocabulary, every new UI need adds a new field variant.

Four designs were weighed:

| Design | Why not |
|---|---|
| A renderer interface owned by the framework | The wire shape would live in two packages. |
| No fixed boundary: each renderer reads and exposes host types in the form layer | Host types reach domain code. |
| Host renderers, such as a Moodle mform renderer, shipped in the framework | The framework would name a host (FW-011, FW-015). |
| Render targets implement ui's renderer interface over a closed, versioned field vocabulary behind one factory; only the host-neutral SPA renderer ships in the framework | Chosen. |

## Decision

- The renderer seam is `Middag\Ui\Form\Contract\FormRendererInterface`, owned by ui. Every render target implements it. Each renderer declares its target with the static `target(): RenderTarget` and turns a `FormInterface` into a `RendererOutput`.
- The framework ships one renderer, `Middag\Framework\Form\Renderer\InertiaRenderer` (target `RenderTarget::Props`, `@internal`), with `InertiaFieldMapper`. It is host-neutral.
- Renderers that produce a host's native widgets exist only in that host's adapter package. The framework has no directory, class or namespace for a host renderer.
- Renderers are registered by tag. A renderer service carries the tag `middag.form_renderer`. `Middag\Framework\Form\Renderer\RendererRegistry` (`@api`) takes a tagged iterator of the tagged services and holds them by `RenderTarget`. `Middag\Framework\Kernel\FrameworkDefaults::register()` (FW-022, the owner of default bindings) defines the registry, and only when the product defines no `RendererRegistry`. It defines `InertiaRenderer` with the tag at a priority above the default one. An adapter adds a renderer by defining a service and tagging it, and redeclares no registry definition, so several modules of one container each add their own renderer. A target with no renderer throws `RuntimeException`. When two renderers share a target, the one the iterator yields last wins. The iterator is ordered by tag priority, higher first, so a renderer tagged without a priority is yielded after the default and replaces it.
- The field vocabulary is closed and versioned with ui's wire contract. Its types are ui's `FieldType` enum. Fields are built only through `Middag\Framework\Form\FieldFactory` (static constructors, private constructor). `AbstractField` validates the field name at construction: snake_case, and not a name the framework reserves. An unknown type or a bad name fails when the field is built, never when it is rendered.
- A renderer never reads a field's host type. It reads the field definition and the ui value objects, and emits ui's wire keys. Wire keys come from ui's constants wherever ui defines one, not from literals in the renderer.
- A new field type is added in ui first, then in the factory, then in each renderer. The framework adds no field type that ui does not declare.
- The field catalog and the anti-corruption rules (what a host renderer may and may not read) live in the reference page listed in `enforced_by`.

## Symfony/Laravel reference

Packages: `symfony/*` 7.4 is v7.4.25 (`framework-bundle` v7.4.24), 8.1 is v8.1.13 (`framework-bundle` v8.1.12); `illuminate/*` is v13.45.0. Symfony Form (`symfony/form`) is not in either vendor tree, so the nearest Symfony piece is the Serializer, which also turns one model into one output per format.

| Behaviour | Reference |
|---|---|
| One interface turns a model into an output; each implementation declares what it supports | Serializer `Normalizer/NormalizerInterface.php` 7.4 and 8.1 `:39` (`normalize`), `:48` (`supportsNormalization`), `:65` (`getSupportedTypes`) |
| The serializer picks the implementation for the data and format | Serializer `Serializer.php` `getNormalizer()` 7.4 `:265`, 8.1 `:278` |
| A collection built from tagged services | DI `Argument/TaggedIteratorArgument.php` 7.4 `:19`, `:34`; 8.1 `:19`, `:35`; DI `Attribute/AutowireIterator.php` 7.4 `:20`, `:32`; 8.1 `:20`, `:30` |
| Unknown names are refused when the object is built | Validator `Constraint.php` 7.4 constructor `:109`, unknown option throws `InvalidOptionsException` at `:183`; 8.1 constructor `:84` ignores the `$options` argument, a PHP argument error rejects an unknown named argument, and an unknown property write throws `InvalidOptionsException` in `__set()` at `:112` |
| Laravel: a registry of engines by name, each resolved lazily by a closure | `illuminate/view` `Engines/EngineResolver.php` `register()` `:33`, `resolve()` `:48` |

Difference between 7.4 and 8.1: 7.4 still evaluates an options array in the `Constraint` constructor (deprecated, `trigger_deprecation` at `:122`) and rejects unknown keys; 8.1 keeps the parameter but does not evaluate it. The framework's rule (fail at construction) holds on both, because it does not use an options array.

## Deliberate exceptions

- **One renderer per target, last yielded wins.** Symfony's serializer asks each normalizer in turn and takes the first that supports the data. Here a target has one renderer, the registry builds a map by target, and a duplicate replaces the earlier entry. The framework's own renderer carries a higher tag priority only so that an adapter renderer tagged without a priority is yielded after it and replaces it.
- **The framework depends on ui for the interface.** ui is the only MIDDAG package the framework requires (FW-011), and the interface has to sit where the wire contract sits.
- **The mapping from every field and modifier to host widgets is repeated in each adapter.** This is the cost of keeping host types out of the framework. Each adapter does the mapping once, against the catalog.
- **No form layer from Symfony.** `symfony/form` is not used. The schema-first engine is FW-003, and its renderers are the ones in this record.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The framework renderer implements ui's interface and reports `RenderTarget::Props` | tests/Form/Renderer/InertiaRendererTest | coded |
| Registry resolves by target, the last renderer yielded for a target wins, a missing target throws | tests/Form/Renderer/RendererRegistryTest | coded |
| The default registry holds the Inertia renderer, an existing `RendererRegistry` definition is not replaced, and a service tagged `middag.form_renderer` is added to it without redeclaring the registry | tests/Kernel/RendererRegistryWiringTest | planned |
| One factory; constructor is private | tests/Form/FieldFactoryTest | coded |
| Name validated at construction (snake_case, reserved names) | tests/Form/Field/AbstractFieldTest | coded |
| Wire keys and condition vocabulary come from ui | tests/Form/Renderer/InertiaFieldMapperTest, tests/Form/Renderer/InertiaFieldMapperSchemaTest, tests/Form/Renderer/InertiaSchemaWireTest | coded |
| No host type or host renderer in the framework | tests/Architecture/NoHostAdapterDirectoryTest; deptrac `Host` layer in `composer check:portability` | coded |
| Every case of ui's `FieldType` has a wire mapping, so the closed vocabulary cannot outgrow the renderer | tests/Form/Renderer/FieldTypeCoverageTest | implemented |

## Consumer impact

- **middag-io/moodle:** the mform renderer implements ui's `FormRendererInterface` for the host's own target and is tagged `middag.form_renderer` next to the default. It maps each field type and modifier of the catalog onto mform elements, and reads no host type from the form layer.
- **middag-io/wordpress:** uses the Inertia renderer. A native renderer for wp-admin screens, if a product wants one, follows the same rule: it lives in the adapter, implements ui's interface and carries the same tag.
- **Demo:** renders forms through the framework's Inertia renderer on all targets and defines no renderer.
- **Boilerplates:** build forms with `FieldFactory` only. They contain no renderer.

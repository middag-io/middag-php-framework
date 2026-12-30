---
title: 'Validation declared as data'
status: accepted
date: 2026-04-13
last-updated: 2026-12-28
lang: en
domains: [framework, forms]
deciders: [leadership]
decision: 'A form schema, or a DTO whose properties carry #[Field] and Symfony constraints and which is mapped by #[MapRequestPayload] or #[MapQueryString], is the single source of render and validation; AbstractFormRequest is an optional escalation; mapped DTOs and form requests fail through one error shape.'
related: [FW-002, FW-004, FW-010, FW-019, FW-021]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/form-lifecycle-and-validation.md]
---

# FW-003: Validation declared as data

## Context

A field declared twice, once for the UI and once for validation, has nothing that ties the two together. A REST endpoint that accepts the same payload cannot share the rules. Page clients and API clients get validation errors in different shapes.

Three ways to declare input exist in the framework, and a developer needs to know which one is the default:

| Way | What it is | Use |
|---|---|---|
| Schema | `AbstractForm::schema()` returns the fields of a form; options, conditions and entity pickers are part of it | pages with a rendered form |
| Mapped DTO | a class with `#[Field]` properties and Symfony constraints, received by the action as `#[MapRequestPayload]` or `#[MapQueryString]` | forms and API endpoints with flat or typed input |
| Form request | `AbstractFormRequest` with a `rules()` method | rules that a property cannot carry |

## Decision

### One declaration, two readers

- A form's schema, or a DTO's `#[Field]` properties, is the single source of rendering and validation. The renderer reads the field shape. `FormValidator` reads the same declaration and enforces it. Nothing declares a field a second time.
- A DTO is a plain class. The action receives it through Symfony's `#[MapRequestPayload]` (body), `#[MapQueryString]` (query) or `#[MapUploadedFile]` (upload). The framework has no DTO attribute of its own. Reading, serialization, names, dates and empty strings are in FW-019.
- `FieldSchemaReader` turns the `#[Field]` properties of a DTO into the same `FieldInterface[]` that `schema()` returns. A field name is the `#[SerializedName]` of the property when it has one, and the snake_case property name otherwise. `#[MapRequestPayload]` reads the same names, so a DTO has one wire name in its form and in its API.
- Server-side rules are Symfony constraints (`#[Assert\*]`) on the property:
  - `FormValidator` enforces the constraints that validate the bare value, on the value converted to the field type (`'42'` becomes `42` for an int field);
  - constraints that need the object (`Callback` naming a method, `Expression`, a `propertyPath` comparison) run when the validator validates the mapped DTO. They do not run for a form built from the same class.
- A field is optional unless it says otherwise. `#[Field(required: true)]` or a `NotBlank` constraint makes it required, and a custom `NotBlank` replaces the default one with its own message.
- **The option that was chosen is checked on the server (amendment of 2026-12-28).** Until then only a static list was checked, and a value of an entity picker or of a loaded list passed whatever it was.
  - A field of choice is a select, a native select, a multiselect, a radio, an autocomplete or an entity picker. `FormValidator` asks the registered source of the field (`EntitySourceInterface::choosable()`), or reads its list, static or loaded. A field with neither accepts no value. An `Assert\Choice` rule counts as a list, alone or inside another constraint, because a DTO property has no other way to declare one. The list of a property typed as a backed enum is its cases. A `Choice` that only the object can read stays with the object, like the other constraints that need it.
  - The field carries the scope of its list, such as the school of the page (`EntityPickerField::scope()`). The form sets it on the server, it is never sent to the browser, and the search endpoint reads it from the form again (`EntitySourceRegistry::searchField()`). A source refuses a scope key it does not know.
  - A value of another scope or of another customer gets the message of one that does not exist.
  - **What the record already holds is accepted as it was (second amendment of 2026-12-28).** The first text refused it, so a person could not correct a telephone in a record whose school had closed. The form says what the record holds (`saved()`, on a select, a radio or a picker), and a value that comes back equal is accepted with no question to the source or the list. In a list, what was there stays and what is new is checked. The value comes from the record, never from the request, so nobody chooses a value that is not allowed, or sends one that the record does not hold. A form that does not call `saved()` refuses it, because the framework does not know the record.
  - A field may ask for another choice: with `mustChooseAgain()`, off by default, the value that is not allowed any more is refused also when it did not change. The alternative of always refusing was rejected by the maintainers: a simple correction would wait for a decision about another field.
  - The source receives what the record holds, and answers a value that is not allowed any more with `allowed: false`. The page receives its name with the same mark, so the screen can show it. A value that the source does not answer is one that the person may not read, and it gets no name. In a list, the value itself is shown.
  - Tags are typed by the person, so they are not a choice.
- Conditional field behaviour (visible, hidden, required, disabled and loading conditions) is schema data read by every renderer and by `ConditionEvaluator`. It is never a callback that a renderer evaluates.
- **The server applies the conditions again (amendment of 2026-12-28).** Until then it evaluated only the condition that makes a field required, so a hidden field that was required stopped the form, and a value sent for it was accepted.
  - A field that its conditions hide, for the values received, is not required and not validated, and `validated()` has no key for it. The absent key means "leave the record as it is": it is never null and never empty.
  - Erasing what the record held is a choice of the form, off by default, because it cannot be undone: a person who changes an option by mistake and saves would lose the value. A form that overrides `clearsHiddenFields()` gives the names in `clearedFields()`, and the code that saves empties them. The block of that form carries `meta.clearsHiddenFields: true`, so the page warns the person; the key is absent in any other form, where the warning would be false. The alternative of always erasing was rejected for that reason.
  - A field that depends on a hidden one reads it as empty. The screen still holds the value of the hidden one and does not send it, so the server cannot know the answer. Then a field that was sent is one that the screen showed, and it is accepted: a field that the person saw is never left out in silence. A client that sends the hidden field, as a page with no JavaScript does, gets the answer of the server.
  - The server compares as the screen does: as text, or as numbers for the four comparisons of order, where a side that is not a number never holds. An empty field is what the screen keeps for its kind, and a text is read as it was typed. The React client is the reference, because it is in use; a copy of its rule is in the tests.

### The form lifecycle

- `FormValueResolver` (FW-019) gives the action a new form for each resolution. On a method that is not safe it hydrates the form from the request payload and validates it. On a safe method it returns the empty form.
- A form never throws for invalid input. It keeps `errors()` (structured `FieldMessage` values) and `isSubmittedAndValid()` in its state. The controller chooses between rendering it again and failing.
- `validated()` returns only the declared fields. A display field, a static field or an undeclared key posted by a client is not part of it. Neither is a field that its conditions hide (above).
- **A form may refuse an undeclared key (amendment of 2026-12-28).** Until then there was no way to ask. It is off by default, because a page may send more than the form needs. A form that overrides `refusesUnknownFields()` gets an error under the name of each key, except the ones that the page sends for itself.
- **A file is checked by what it is (amendment of 2026-12-28 for the empty file and the name).** The size is measured on the server and the type is read from the content, never from what the client says. An empty file is refused. With `accept()`, so is a file whose name says one type and whose content is of another, such as a picture named `report.pdf`: who opens it later would believe the name. A content that is read as many types, such as plain text or a compressed file, does not contradict a name. A field with no `accept()` or no `maxSize()` has no limit of that kind: only the product knows its case.
- **Every text and list of a form has a limit (amendment of 2026-12-28).** Until then a field with no declared limit accepted any size. The default is 10,000 characters and 1,000 items, the same for a short and for a long text, and a field that says its own limit keeps it. A larger default for long texts was considered and rejected: one number is easier to know, and a field that needs more says so.

### FormRequest is an escalation

- `AbstractFormRequest` exists for cross-field rules, rules that need the database, and rules shared with a REST endpoint. It is never the default path. It is a service, so it can take dependencies (FW-019).
- It follows Laravel's `FormRequest` for its input: query and body, the body wins, whitespace trimmed, `''` read as `null`. The four differences from Laravel are in FW-019.
- Pairing a form request with a form is a convention of the controller signature. The two resolvers are independent. The framework does not enforce the pairing, and nothing checks that a schema rule and a form request rule for the same field agree.

### One error shape

- A mapped DTO and a form request fail with the framework's validation exception, carrying a field-level error map of structured messages. The kernel renders it in two ways (FW-010, FW-019):
  - a JSON or XHR client gets HTTP 422 with `{success, error: 'validation_failed', message, errors}`;
  - a browser or Inertia client with a session gets the errors stored in `FlashedErrors` (FW-021) and a redirect back with status 303. The bag name comes from the `X-Inertia-Error-Bag` request header.
- The 422 body and the stored errors carry the same messages (`Middag\Framework\Http\Validation\ValidationErrorBag`, FW-019).
- A form carries its errors in its state (above). A controller that fails a submission throws the same exception with a field map of messages (strings or translatable messages), and the same two renderings apply.

## Symfony/Laravel reference

Versions: `symfony/http-kernel` and `symfony/validator` v7.4.25 and v8.1.13; `laravel/framework` v13.45.0. Every line was opened in both trees. FW-019 lists the resolver and serializer lines.

| Behaviour | 7.4 | 8.1 |
|---|---|---|
| A mapped DTO is validated with the Symfony validator, and a failure is an `HttpException` with a `ValidationFailedException` | `http-kernel/Controller/ArgumentResolver/RequestPayloadValueResolver.php` `:125-164` | `:131-180` |
| The status of that failure is an attribute argument (422 for a payload) | `http-kernel/Attribute/MapRequestPayload.php` `:42` | `:45` |
| Attribute mapping of constraints on properties | `validator/ValidatorBuilder.php` `:212` (`enableAttributeMapping()`) | `:213` |
| `Assert\Collection`: required and extra fields | `validator/Constraints/Collection.php` `:47-55`; `CollectionValidator.php` `:60`, `:70` | `Collection.php` `:45-53`; `CollectionValidator.php` `:60`, `:70` |
| Laravel form request: `validated()`, authorization, failure with redirect | `Illuminate/Foundation/Http/FormRequest.php` `:393-396`, `:348-355`, `:315-322`; `Illuminate/Validation/ValidatesWhenResolvedTrait.php` `:17-29` | |
| Laravel input: body wins over query | `Illuminate/Http/Concerns/InteractsWithInput.php` `:142-147` | |

## Deliberate exceptions

- **Symfony Form is not used.** The form engine is the framework's own, so one declaration serves the renderer (FW-004) and the validator, and the same class is an API DTO. It differs from Symfony Form on purpose: a field is optional by default, a submission is a flat or JSON payload on any unsafe method, CSRF is checked once for every unsafe request (FW-021), and field names are snake_case. FW-019 gives the reasons.
- **A form does not throw.** Symfony's `#[MapRequestPayload]` and Laravel's `FormRequest` fail the request. A form keeps its errors so a page can render it again with the user's input. The shared error shape applies to the other two ways.
- **Constraints that need the object run only for a mapped DTO.** A form validates field by field, so it cannot run them.
- **The framework does not check that a schema rule and a form request rule agree.** The pairing is the controller author's choice, and a check would need the form request to declare which form it belongs to.
- **`AbstractFormRequest` is Laravel's name with Symfony constraints.** The differences are in FW-019.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| A form hydrates, validates and exposes only its declared fields | `tests/Form/AbstractFormTest` | coded |
| `FormValidator` enforces required, length, pattern and custom constraints; a field is optional by default; `NotBlank` makes it required | `tests/Form/FormValidatorTest` | coded |
| `FormValidator` checks a chosen value against the source or the list of its field, in the scope the form declares; no source and no list accepts nothing; what the record holds is accepted as it was, unless the field asks for another choice | `tests/Form/FormChoiceTest`, `tests/Form/FormValidatorTest` | coded |
| A select of a DTO accepts and refuses the same values in the form and on the hydrated object: an enum, a `Choice` inside another constraint, a `Choice` with a method that is not static | `tests/Form/DtoChoiceTest` | coded |
| An undeclared key is left out, or refused under its name when the form asks; a text and a list with no declared limit stop at 10,000 characters and 1,000 items, and a declared limit wins | `tests/Form/FormLimitTest` | coded |
| A file is measured on the server; an empty one, another type and a name that says another kind of file than the content are refused | `tests/Form/FormServerConstraintsTest` | coded |
| The search of a field reads its scope from the form | `tests/Form/EntitySourceRegistryTest` (`theSearchOfAFieldReadsTheScopeFromTheForm`) | coded |
| `FieldSchemaReader` builds the schema from `#[Field]` properties and the validator enforces their constraints | `tests/Form/FieldSchemaReaderTest` | coded |
| `FieldSchemaReader` names a field by `#[SerializedName]`, then snake_case, and `#[MapRequestPayload]` reads the same name | `tests/Form/FieldSchemaReaderTest` (`testSerializedNameWinsThenSnakeCaseAndMapRequestPayloadReadsTheSameName`) | coded |
| A constraint that needs the object runs for a mapped DTO and is left out of the form | `tests/Form/FieldSchemaReaderTest` | coded |
| A mapped DTO is validated before the action and a failure is the shared error | `tests/Http/ArgumentResolver/RequestPayloadMappingTest` | coded |
| One error shape: 422 body, or flash and 303; same messages in both | `tests/Http/EventListener/ValidationFailedListenerTest`, `tests/Http/Validation/ValidationErrorBagTest` | coded |
| An invalid form stays in its state and does not throw | `tests/Http/FormSubmissionKernelTest` | coded |
| A submitted payload is normalized by the schema: trim (Laravel's `Str::trim()`, passwords never), `''` to `null`, typed values, read-only fields dropped | `tests/Form/InputNormalizerTest` | coded |
| A form request validates through `rules()` and throws the validation exception | `tests/Http/Request/AbstractFormRequestTest` | coded |
| A form request is never required for a form or a mapped DTO | `tests/Http/ArgumentResolver/FormValueResolverTest` | coded |
| Conditional behaviour is schema data | `tests/Form/ConditionEvaluatorTest` | coded |
| What the record holds reaches the page with its name, marked when it is not allowed any more | `tests/Form/SavedChoiceOnThePageTest` | coded |
| The server and the screen give the same answer for a condition, and what the person saw and filled arrives | `tests/Form/FormConditionParityTest` | coded |
| A hidden field is not required, and a value sent for it does not arrive, also through a chain of hidden fields | `tests/Form/FormHiddenFieldTest` | coded |
| The record keeps what it had in a hidden field, unless the form asks for the list of the fields to empty | `tests/Form/FormHiddenFieldTest` | coded |
| The lifecycle, field catalog and escalation rules are documented | `docs-middag-dev:docs/framework/reference/form-lifecycle-and-validation.md` | coded |

## Consumer impact

- **middag-io/moodle:**
  - plugin controllers receive DTOs as `#[MapRequestPayload]` or `#[MapQueryString]` arguments and declare rules as property constraints;
  - a form request is used where a rule needs Moodle data (a capability, a course record);
  - a moodleform post is not a form of this engine. A DTO read from one follows the empty-string treatment in FW-019.
- **middag-io/wordpress:**
  - admin and REST controllers use the same attributes, form requests and forms, because both kernels resolve arguments through the Symfony resolver (FW-019);
  - the adapter builds the request with `wp_unslash` applied, so a DTO and a form request read the text the user typed.
- **Demo:**
  - `domain/` declares one DTO with `#[Field]` and constraints and uses it as a page form and as a JSON endpoint on every target;
  - a rule that needs the repository lives in a form request.
- **Boilerplates:**
  - both ship one DTO with `#[Field]`, one form action and one form request action;
  - date properties carry `#[Context]` with the format (FW-019).

---
title: 'Argument resolution and request input on the Symfony ArgumentResolver'
status: accepted
date: 2026-12-04
last-updated: 2026-12-29
lang: en
domains: [framework, http, forms]
deciders: [leadership]
decision: 'Controller arguments are resolved by the Symfony ArgumentResolver with the official value resolvers plus four own-named ones (route scalars, Inertia, Form, FormRequest); a DTO is mapped only by #[MapRequestPayload], #[MapQueryString] and #[MapUploadedFile] on a request serializer with snake_case names, and a 422 from them takes the same path as every other validation failure (one exception: a required `#[MapUploadedFile]` that is absent keeps Symfony's bare 422, with no field error); AbstractFormRequest follows Laravel (query and body, body wins, trim, empty string to null); every controller is a tagged service and services reach actions through the Symfony controller locator, with closures and unregistered controllers as explicit errors.'
related: [FW-001, FW-003, FW-004, FW-006, FW-010, FW-020, FW-021, FW-022, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/form-lifecycle-and-validation.md]
---

# FW-019: Argument resolution and request input on the Symfony ArgumentResolver

## Context

An action receives its arguments from the request: the matched route values, the request itself, services, a form, a validated request object, a mapped DTO. A developer who knows Symfony expects one extensible chain with Symfony's argument attributes. Several forces pull the other way:

- **Extensibility.** A chain built by hand for each request cannot take a resolver from a component or an adapter, and ignores `#[ValueResolver]`, `#[MapQueryParameter]`, `#[MapDateTime]` and every other Symfony argument attribute. Alternative rejected: a fixed chain of the framework's own classes.
- **Honest attribute names.** Symfony's `#[MapRequestPayload]` reads the body only and `#[MapQueryString]` reads the query only. A framework DTO attribute that looks like Symfony's but reads the query string and the body together, on every method, is the worst case for a reader who trusts the name. Alternative rejected: a framework attribute beside Symfony's.
- **Services by a locator.** With private services (FW-022), a resolver that fetches any class-typed argument from the whole container sees only what something else injects, and it runs before any `#[Map*]` could. Services reach an action through Symfony's controller argument locator, which needs every controller to be a tagged service. A controller outside the container and a closure cannot receive services that way, and the failure must not wait for runtime.
- **Route values.** Symfony 8.1 answers 404 for a route value that cannot become the declared scalar type (`abc` for an `int`). Symfony 7.4 passes the raw value through, and PHP then raises a `TypeError` (a 500). The framework supports 7.4 to 8.x, so the behaviour must be fixed once.
- **Empty strings and dates.** An HTML form sends `''` for an empty optional field and `2026-12-24` for a date. The serializer treats both in ways that differ between 7.4 and 8.1.

Two locators take part, and the text keeps their names apart. `middag.controller_locator` holds the tagged controller services and serves the controller resolver (FW-001). The argument locator is the one Symfony's `RegisterControllerArgumentLocatorsPass` builds per action, and `ServiceValueResolver` reads it.

The supported range is Symfony 7.4 to 8.x. Every Symfony reference below was opened in both lines.

## Decision

### Where resolution happens

The HTTP kernel (FW-001) is Symfony's `HttpKernel`. It calls the Symfony `ArgumentResolver` after `kernel.controller` and before `kernel.controller_arguments`. Two consequences:

- The access gate and the route middleware run before any argument is resolved (FW-020). A request that the gate refuses never has its body parsed, coerced or validated, so a refused caller learns nothing from a field error.
- `kernel.controller_arguments` is the event where `#[MapRequestPayload]`, `#[MapQueryString]` and `#[MapUploadedFile]` do their work.

The framework registers the `argument_resolver` definition, the `argument_metadata_factory` and the resolvers below in `FrameworkDefaults::register()` (FW-022). `KernelPasses::register()` adds Symfony's `RegisterControllerArgumentLocatorsPass` and `ControllerArgumentValueResolverPass`, both in `PassConfig::TYPE_BEFORE_OPTIMIZATION`. The second pass reads the `kernel.debug` parameter, which the `ContainerFactory` sets from its debug flag and `StandaloneApp` sets from its `debug` option (FW-025).

### The resolver list

The list is the Symfony list with its priorities, plus the own-named resolvers. The tag is `controller.argument_value_resolver`, and the order is by priority, then by registration order.

| Priority | Resolver | Source |
|---|---|---|
| 120 | `RequestValueResolver`, `SessionValueResolver` | Symfony |
| 110 | `InertiaValueResolver`, `FormRequestValueResolver`, `FormValueResolver` | own, `Middag\Framework\Http\ArgumentResolver` |
| 100 | `BackedEnumValueResolver`, `UidValueResolver` | Symfony |
| 100 | `RouteDateValueResolver`, with Symfony's `DateTimeValueResolver` inside and under its name | own |
| 100 | `RouteScalarValueResolver`, registered after the three above | own |
| 0 | resolvers a component adds | component |
| -50 | `ServiceValueResolver` | Symfony |
| -100 | `DefaultValueResolver` | Symfony |
| -150 | `VariadicValueResolver` | Symfony |
| -200 | `NotTaggedControllerValueResolver` | Symfony (registered in every environment) |
| -250 | `UnresolvableClosureArgumentValueResolver` | own |

Targeted resolvers (tag `controller.targeted_value_resolver`, selected by an attribute):

- `RequestPayloadValueResolver` (also a `kernel.event_subscriber`), for `#[MapRequestPayload]`, `#[MapQueryString]` and `#[MapUploadedFile]`;
- `QueryParameterValueResolver`, for `#[MapQueryParameter]`;
- `RequestHeaderValueResolver`, for `#[MapRequestHeader]`, registered only when the class exists (Symfony 8.1 and later).

Symfony's `RequestAttributeValueResolver` is not registered as a service. `RouteScalarValueResolver` takes its place, with the 8.1 behaviour on both lines. `#[ValueResolver(Class::class)]` pins or disables a resolver per argument, as in Symfony.

### Own value resolvers

All four implement `Symfony\Component\HttpKernel\Controller\ValueResolverInterface` and take no container: each one receives a locator built by a compiler pass from a tag: one `Middag\Framework\Kernel\Container\TaggedLocatorPass` instance per tag (`middag.form`, `middag.form_request`, `middag.inertia_entry`), registered by `KernelPasses::register()` (FW-022) in `TYPE_BEFORE_OPTIMIZATION` at priority 0. They do not depend on the argument locator, so they also work for closures.

| Class | Supports | Behaviour |
|---|---|---|
| `InertiaValueResolver` | an argument typed with a class that is in the locator of services tagged `middag.inertia_entry` | returns that service. `FrameworkDefaults::register()` tags `InertiaFactory`; a host adapter tags its own Inertia service classes (its UI descriptors, for example). `InertiaAdapter` is a static entry point (FW-006, FW-016), not a service and not a facade of FW-022, so it is never an argument. FW-006 owns the Inertia API. |
| `FormValueResolver` | an argument whose type is a `FormInterface` class | takes a new instance from the locator of services tagged `middag.form`. On a method that is not safe (`!$request->isMethodSafe()`), it hydrates the form with `$request->getPayload()->all()` and validates it. On a safe method it returns the empty form. |
| `FormRequestValueResolver` | an argument whose type is a `FormRequestInterface` class | takes a new instance from the locator of services tagged `middag.form_request`, calls `initialize(Request $request)`, then `validate()`. |
| `RouteScalarValueResolver` | the route values of the request | see the next section |

Rules:

- `ServiceDiscovery` autoconfigures `FormInterface` with the tag `middag.form` and `FormRequestInterface` with `middag.form_request`. Both definitions are not shared (`setShared(false)`), so every resolution is a new object with fresh state. A shared form would carry its state from one argument to the next, and from one request to the next in a long-running host.
- The locator is a `ServiceLocatorArgument` over a `TaggedIteratorArgument` indexed by service id, which is the class name.
- A type that is a form or a form request but is missing from its locator makes the resolver throw `NearMissValueResolverException`, which names the class and the tag. The `ArgumentResolver` adds it to its error message (`ArgumentResolver.php:109-122`).
- `FormRequestInterface` declares `initialize(Request $request): void`, and `AbstractFormRequest` has no constructor. A form request is a service, so it can take constructor dependencies (a repository for a rule that needs the database). The request comes through `initialize()` because Symfony does not inject the `Request` into a service. `input()` before `initialize()` throws `LogicException`.
- `FormValueResolver` never throws for invalid input. The form carries `errors()` and `isSubmittedAndValid()`, and the controller chooses between rendering it again and failing. The form engine is described in FW-003 and FW-004.

### Route values

`RouteScalarValueResolver` has the body of Symfony 8.1's `RequestAttributeValueResolver::resolve()`:

- a variadic argument, or a name that is not a request attribute, resolves to nothing;
- `null` reaches a nullable argument as `null`;
- no type, a union type or an intersection type gets the raw value;
- `string` accepts a scalar or a `Stringable`, `bool` uses `FILTER_VALIDATE_BOOL` with `FILTER_NULL_ON_FAILURE | FILTER_REQUIRE_SCALAR`, and `int` and `float` coerce as PHP does for a typed argument, so `06` becomes `6`;
- a value that cannot be coerced (`abc` for an `int`, an overflowing integer, `maybe` for a `bool`) is a `NotFoundHttpException`;
- **a fraction for an `int` is a `NotFoundHttpException` too (amendment of 2026-12-28).** Until then `1.9` was cut to `1`, as in Symfony 8.1, which answers for another record than the one asked. A form and a DTO already refused it. `1.0` is still `1`.

Differences between the two lines, and what the framework does:

- **Route scalars.** 7.4 returns the raw attribute and never answers 404 (`RequestAttributeValueResolver.php:25-28`). 8.1 coerces and answers 404 (`:26-76`). The framework registers its own resolver on both lines, so the behaviour is the 8.1 one. When the supported range excludes 7.4, Symfony's resolver is registered in place of the class, if it also refuses a fraction for an `int`.
- **Backed enums.** For a route attribute that is neither an int nor a string, 7.4 throws `LogicException` and 8.1 answers 404 (`BackedEnumValueResolver.php` 7.4 `:55-57`, 8.1 `:58-60`). A route value from the URL is always a string, so the difference needs a listener that sets an array or an object as a route attribute. The framework does not shim it.
- **Pinned arguments.** `ArgumentResolver` appends `new RequestAttributeValueResolver()` after a pinned resolver (`ArgumentResolver.php:75-79`). On 7.4 that fallback gives a raw route value. The framework does not replace it, because it is not a service.

Route values from the URL reach the request attributes through the router listener (FW-001).

### Extension by tag

- A component adds a resolver by implementing `ValueResolverInterface`. `ServiceDiscovery` autoconfigures the interface with the tag `controller.argument_value_resolver` (priority 0), as Symfony's `FrameworkExtension` does. A resolver at priority 0 runs after the route scalars and before `ServiceValueResolver`, so it can take a class-typed argument before the service resolver does.
- A component chooses another priority with an explicit tag, and registers a targeted resolver with `controller.targeted_value_resolver`.
- A host adapter adds resolvers through the same tag (FW-001 names this extension point).

### Services in arguments

- Every controller is a service tagged `controller.service_arguments` before the compile. `RegisterControllerArgumentLocatorsPass` then builds the argument locator that `ServiceValueResolver` reads. The tag is added by autoconfiguration, as in Symfony:
  - `ServiceDiscovery` autoconfigures `ControllerInterface`, `Symfony\Component\HttpKernel\Attribute\AsController` (tag `controller.service_arguments`) and `Symfony\Component\Routing\Attribute\Route` (tags `controller.service_arguments` and `routing.controller`);
  - discovery or `config/services.php` registers the controller. The routes come from services tagged `routing.controller`, which Symfony's `Symfony\Component\Routing\DependencyInjection\RoutingControllerPass` feeds to the attribute loader (FW-025), and `Middag\Framework\Http\Routing\RouteLoader` adds no definition.
- The pass makes a tagged controller public (`RegisterControllerArgumentLocatorsPass.php:56`). That is Symfony's behaviour. It does not change the visibility rule of FW-022 for the framework's own code.
- A routed controller that is not a service fails when its routes are loaded (at boot, not on the first request) with a `LogicException` that names the class. `Middag\Framework\Http\Routing\RouteLoader` checks at load time that each routed controller is in `middag.controller_locator` and throws the `LogicException` otherwise. A compiled container cannot take a new definition, so the loader only checks `has()`, and it never calls `setPublic(true)`. The loader also refuses a static action (`Class::method` with a static method) with a `LogicException` that names the route: `ControllerResolver` catches the error that `instantiateController()` raises and returns `'Class::method'` for a static method (`ControllerResolver.php:126-137` in both lines), so the resolver cannot refuse it.
- The controller resolver is `Middag\Framework\Http\Controller\LocatorControllerResolver` (FW-001). It extends `ContainerControllerResolver` (`ContainerControllerResolver.php:33-53` in both lines) and overrides `instantiateController()`. Its container is `middag.controller_locator`, so it refuses a class that is not a tagged controller service, with a `LogicException` that tells the developer to register the controller, instead of calling `new`.
- A closure route handler can receive what does not come from the locator: the `Request`, the route values, the session, the own resolvers above, `#[Map*]` attributes and Symfony's value resolvers. A closure argument typed with a class or interface that no resolver supplies (and that has no default and is not nullable) throws `LogicException` from `UnresolvableClosureArgumentValueResolver`. The message says that a closure cannot receive services and that the handler belongs in a controller. A first-class callable of a controller action is a closure and follows the same rule.
- `NotTaggedControllerValueResolver` covers a controller that is a service without the tag. In Symfony it exists only in debug. The framework registers it in every environment, because the message is cheap and the failure is silent without it.
- No class in the chain reads a service by id from the full container.

### Mapped DTOs

A DTO is a plain class. It is mapped only by Symfony's attributes, resolved by `RequestPayloadValueResolver`. The framework has no DTO attribute and no DTO hydrator.

| Attribute | Reads | Failure status |
|---|---|---|
| `#[MapRequestPayload]` | the body only: form, JSON and `+json` suffix formats by default | 422 |
| `#[MapQueryString]` | the query string only | 404 (Symfony's default) |
| `#[MapUploadedFile]` | one named upload, or a list | 422 |

A required `#[MapUploadedFile]` argument whose upload is absent is Symfony's bare 422 `HttpException`, with no `ValidationFailedException` behind it, so it has no field map and the client gets the plain HTTP error, not a field error. The framework keeps this as Symfony has it. To get a field error for a missing upload, declare the argument nullable and check it in the action, or use the form engine's `File` field with `required()`.

The resolver is built with:

- **Serializer.** The service `middag.request_serializer`, built by `SerializerFactory::create(new CamelCaseToSnakeCaseNameConverter(), [new JsonEncoder()])`. `create()` takes the encoders as a second argument, `list<EncoderInterface|DecoderInterface> $encoders = []`, and builds a serializer with no encoder when the list is empty. The service has the Symfony normalizers in Symfony's order, a `MetadataAwareNameConverter` over the camel-to-snake converter (a `#[SerializedName]` wins), the attribute metadata (`#[Context]`, `#[SerializedName]`) and the `JsonEncoder`. The encoder is required: `RequestPayloadValueResolver` calls `deserialize()` for a JSON body (`RequestPayloadValueResolver.php` 7.4 `:255`, 8.1 `:280`), which a serializer without encoders cannot do and would answer with 415. XML is not supported, and a request in XML gets 415. A component adds `XmlEncoder` by decorating the service. The serializer that renders Inertia props (FW-006) is a different service: it comes from `SerializerFactory::create()` with no name converter and no encoder, so it keeps the property names.
- **Validator.** One container validator, the service `validator` (also `ValidatorInterface`), built by `RequestSerializerDefinitions::createValidator()`: attribute mapping and a `ContainerConstraintValidatorFactory` over the tagged constraint validators. A host that binds its own `validator` keeps it. The DTO mapping, the form engine and `AbstractFormRequest` all take this one validator; a form request has no fallback and throws `LogicException` if it is validated without `useValidator()`.
- **Translator.** The bound `TranslatorInterface`, domain `validators`, is passed to the validator when the container has one, so a violation reads the same translated message everywhere. Without a bound translator the violations keep their template and parameters (`This value should be of type {{ type }}.`), and `Middag\Framework\Http\Validation\ValidationErrorBag` translates them at the HTTP boundary.

Wire names are snake_case: the property `fullName` reads `full_name`. The same DTO read by `#[Field]` for a form has the same names (FW-003).

Differences between the two lines in this resolver, which the framework accepts as they are:

- **Listener priority.** The listener runs on `kernel.controller_arguments` at priority 0 in 7.4 (`getSubscribedEvents()` `:194-199`) and at -10100 in 8.1 (`:211-218`). Neither line runs it before the framework's gate, which is on `kernel.controller`. A component listener on `kernel.controller_arguments` sees mapped arguments on 7.4 and unmapped ones on 8.1 when its priority is between 0 and -10100.
- **Files in a payload.** 8.1 merges `$request->files` into a form payload (`mergeParamsAndFiles()` `:303-323`). 7.4 does not. A DTO that holds an `UploadedFile` property works on 8.1 only, and the framework uses `#[MapUploadedFile]` for uploads.
- **Empty bodies and variadics.** `mapWhenEmpty` exists on 8.1 only, and 7.4 refuses every variadic argument that is not an upload (`:83-85`) where 8.1 refuses only `#[MapQueryString]` (`:89-91`). Controllers that must run on both lines use neither.
- **Extra attributes and header mapping.** 8.1 can report extra attributes as violations (`RequestPayloadValueResolver.php:151-157`, through `PartialDenormalizationException::getExtraAttributesError()` at `:62`) and has `#[MapRequestHeader]`. 7.4 has neither. The report matters only when a DTO sets `allow_extra_attributes: false` in `serializationContext`, because the object normalizer ignores extra keys by default. The payload resolver of 8.x does not ask for that report, so with that option both lines stopped with an exception that is no answer. The framework collects them on both (amendment of 2026-12-29): `UnknownFieldDenormalizer` (`@internal`) puts the unknown fields beside the type errors, and the answer is a 422 with `validation.unknown_field` under the name of each.

Uploads use POST. `Request::createFromGlobals()` parses a PUT, PATCH or DELETE body that is not urlencoded only on PHP 8.4 and later (`Request.php` 7.4 `:304-321`: below PHP 8.4 it reads only an urlencoded body, from `:316` it calls `request_parse_body()`; 8.1 `:346-351` always calls it, and `http-foundation` 8.1 requires PHP 8.4.1).

### Validation failure takes one path

`RequestPayloadValueResolver` throws `HttpException::fromStatusCode($status, ..., new ValidationFailedException(...))`. `Middag\Framework\Http\EventListener\ValidationFailedListener` listens on `kernel.exception` at priority 62: after `WrappedExceptionUnwrapListener` (64, FW-010), so a `HandlerFailedException` that wraps the validation `HttpException` is unwrapped first, and above Symfony's `ErrorListener` (0 and -128) and every listener that builds a response.

- When the throwable is an `HttpException` with status 422 whose previous exception is a `ValidationFailedException`, the listener builds a `MiddagValidationException`. The error map comes from `ValidationErrorBag::fromViolations()`, which also serializes it to the `FieldMessage` shape, and the DTO class, for the field names, comes from `ValidationFailedException::getValue()`. When that value is not an object (the serializer failed before it built one), the errors are keyed by the violation path as it is. It sets the new exception with `$event->setThrowable()`.
- The validation response is then the same as for every other validation failure (FW-010):
  - a JSON or XHR client gets 422 with `{success: false, error: 'validation_failed', message, errors}`, each message in the ui `FieldMessage` shape;
  - an Inertia or browser client with a session gets the errors stored in `FlashedErrors` (FW-021) and a redirect back with status 303, which the Inertia client follows with GET. The bag name comes from `X-Inertia-Error-Bag`;
  - a request with no session gets the 422.
- A status other than 422 keeps its status, headers and code and renders as the plain `HttpException`, but the listener replaces it with one whose message is the status text and that has no previous, because Symfony built both messages from the posted value. `#[MapQueryString]` therefore answers 404 by default, as in Symfony. A component that wants the field-level shape for a query DTO sets `validationFailedStatusCode: 422`, and the listener then converts it.
- An `AbstractController` reads the body before the arguments are resolved. A body that says that it is neither a form nor JSON, and is not JSON, is a 415 there too (amendment of 2026-12-29), and in a form, an `AbstractFormRequest` and `RequestPayload` (2026-12-31). A form that PHP refused for its size is a 413, from `RefusedFormListener`.
- A 400 (malformed JSON, `+xml` that cannot be decoded), a 415 and an `HttpFoundation` `JsonException` (a `RequestExceptionInterface`, which the kernel turns into a 400, `HttpKernel.php` 7.4 `:83`, 8.1 `:86`) are not validation failures and are never converted.

### Dates from a form

An HTML form sends `2026-12-24`. The `DateTimeNormalizer` default is RFC 3339, so the value falls to the loose `new DateTime()` parser. 7.4 does it silently, 8.1 emits a deprecation, and 9.0 will throw `NotNormalizableValueException` (a 422) (`DateTimeNormalizer.php` 7.4 `:125-133`, 8.1 `:125-139`).

The DTO property declares the format:

```php
#[Context(denormalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
public \DateTimeImmutable $dueOn;
```

- The `defaultContext` of the serializer is not changed. It would change every date the serializer reads or writes.
- `createFromFormat('Y-m-d', ...)` fills the unspecified time fields with the current time. A DTO that needs midnight declares `'!Y-m-d'`.
- With `FORMAT_KEY` in the context the loose parser is not reached, so there is no deprecation on 8.1 and no failure on 9.0 (`DateTimeNormalizer.php` `:113-123`).

### Empty strings

- **JSON.** The ui contract sends `null` or omits the key for an empty optional field. The DTO does not turn `''` into `null`, so a `''` in JSON stays `''`.
- **Form and query input.** Symfony reads it in the `csv` format, which has type conversion. With a nullable type other than `string`, `''` becomes `null` (`AbstractObjectNormalizer.php` 7.4 `:1129-1131`, 8.1 `:860-862`) and `?array` becomes `[]` (7.4 `:568-570`, 8.1 `:603-605`). The `csv` path is taken when the payload has only string scalars (`RequestPayloadValueResolver.php` 7.4 `:247`, 8.1 `:272`), which is every form post.
- **`?string` from a form arrives as `''`**, as in Symfony (7.4 `:572-574`, 8.1 `:607-609`). `Length(min)` and `Choice` then fail on `''` (`LengthValidator.php:30`, `ChoiceValidator.php:40`), while `Regex` and `Email` skip it (`RegexValidator.php:33`, `EmailValidator.php:54`).

**Decision: there is no denormalizer that turns `''` into `null`. The treatment is documented.** The reasons:

1. It is possible only by duplicating the serializer's type resolution. The object normalizer does not call a denormalizer for a property of a built-in type such as `string` (the `''` is read at the lines above and returned). A hook has to read the property types before denormalizing: through PropertyInfo, whose API differs between 7.4 (`getBuiltinType()`) and 8.1 (`TypeIdentifier`) at the same place (`AbstractObjectNormalizer.php` 7.4 `:565`, 8.1 `:600`), or through reflection on each property type, which repeats what the normalizer already resolves. Either way the framework would copy serializer internals and own the difference. Rejected for that cost and for reasons 2 to 4.
2. Nullable types other than `string` already work, so the case that is left is small.
3. A global rule changes the meaning of `?string` for every component, against Symfony. A form that must tell `''` from `null` could not.
4. A cheap, explicit treatment exists. A DTO declares what an empty form field means:
   - `public string $nickname = ''` with the constraints that accept `''`, or
   - `public ?string $nickname = null` with `#[Assert\AtLeastOneOf([new Assert\Blank(), new Assert\Length(min: 3)])]`, which accepts `''` and `null` and applies the length to anything else, or
   - `AbstractFormRequest`, which maps `''` to `null` for the whole input (next section).

The framework's reference page for this ADR lists the three treatments.

### AbstractFormRequest

`AbstractFormRequest` follows Laravel's `FormRequest`. It is the escalation for rules that need more than property constraints (FW-003).

- **Input.** `input()` merges the query string and the body, and **the body wins**: `$request->getPayload()->all() + $request->query->all()`. This is Laravel's `$this->getInputSource()->all() + $this->query->all()`. `getPayload()` reads the form body, or decodes JSON when the body is JSON. A malformed or non-array JSON body is Symfony's `JsonException` (a `RequestExceptionInterface`), which the kernel turns into a 400. An empty body falls back to the query string.
- **Normalization.** Applied inside `input()`, in Laravel's order: trim, then `''` to `null`.
  - Trim is `Illuminate\Support\Str::trim()`: whitespace, the invisible characters and `" \n\r\t\v\0"` are removed, with Laravel's linear expression (`StringTrimmer`). The `$except` keys are matched as `Str::is()` does. The keys `password`, `current_password` and `password_confirmation` are never trimmed (Laravel's default `$except`). A subclass extends the list with `protected array $trimExcept`.
  - Both steps run on nested arrays.
- **Rules.** `rules()` returns `array<string, Constraint|list<Constraint>>` and runs as an `Assert\Collection` with extra fields allowed. `validated()` returns only the declared fields. A field declared with a nested `Assert\Collection` keeps only the keys of that collection, through every composite (`Optional`, `Required`, `All`, `Sequentially`, a compound). Under a `When` only the branch that ran contributes keys, and under an `AtLeastOneOf` only the alternative that passed: a key declared only by a branch that did not run was never validated and never comes back. The branch is the one the validator chose, recorded while it ran, so a condition that reads `value`, `this` or `context` is not evaluated twice. When the branch that ran declares no collection but another branch does, the field keeps no key.
- **Failure.** `validate()` throws `MiddagValidationException`, so it takes the response path above.
- **Documented differences from Laravel (four).**
  1. Rules are Symfony constraints, not Laravel rule strings.
  2. Authorization is `#[Auth]` on the action (FW-020). There is no `authorize()`.
  3. A failure is the 422 body or the Inertia flash and a 303 back. There are no `$redirect`, `$redirectRoute` or `$errorBag` properties and no redirect-back configuration. The error bag comes from `X-Inertia-Error-Bag`.
  4. Uploaded files are not part of `input()` or of the validated data. Use `#[MapUploadedFile]` or `$request->files`.
- **Scope.** Laravel runs trim and empty-to-null as global middleware for every request. Here they run inside `AbstractFormRequest::input()` only, so `#[Map*]` is not affected: the text of a DTO is never changed. Since 2026-12-28 a required property with only spaces is refused all the same, because `NotBlank` on a property of an object reads the text without the spaces around it (`VisibleTextNotBlankValidator`), except a password. For `''`, a DTO relies on the treatment in the previous section. The form engine does not use `input()` either: it has its own normalization, `InputNormalizer` (FW-003), which trims with the same `StringTrimmer`.
- **URL data.** The URL is part of the input, as in Laravel. The docblock and the reference page say so and tell the author to declare every field the action reads.

### The form engine

The form engine stays the framework's own (FW-003, FW-004), entering the resolver list as `FormValueResolver`. Symfony Form is not used. The differences are deliberate and documented:

- `#[Field]` has `required: false` by default. A field is required when `required: true` or a `NotBlank` constraint says so (FW-004).
- A form is submitted on any method that is not safe, with a flat or JSON payload. It does not read a nested `form[field]` payload.
- CSRF is not a per-form concern. It is part of the access gate (FW-020, FW-021), which checks the unsafe requests it covers before arguments are resolved. A form has no token field of its own.
- Field names are snake_case. `FieldSchemaReader` reads `#[SerializedName]` first and falls back to the snake_case property name, as the `MetadataAwareNameConverter` of the request serializer does, so a DTO has the same names in its form and in `#[MapRequestPayload]`.

## Symfony/Laravel reference

Versions: `symfony/http-kernel`, `symfony/http-foundation`, `symfony/serializer`, `symfony/validator` and `symfony/dependency-injection` v7.4.25 and v8.1.13; `symfony/framework-bundle` v7.4.24 and v8.1.12; `laravel/framework` v13.45.0. Every line was opened in both trees. Where the two lines differ, both are listed.

| Behaviour | 7.4 | 8.1 |
|---|---|---|
| Kernel order: `kernel.controller`, `ArgumentResolver::getArguments()`, `kernel.controller_arguments` | `http-kernel/HttpKernel.php` `:183`, `:187`, `:190` | `:187`, `:191`, `:195` |
| `RequestExceptionInterface` becomes a 400 | `HttpKernel.php` `:83` | `:86` |
| `ArgumentResolver`: pinning and disabling with `#[ValueResolver]` | `http-kernel/Controller/ArgumentResolver.php` `:58-80` | same lines |
| `ArgumentResolver`: resolver loop and the error message | `ArgumentResolver.php` `:84-122` | same lines |
| `ValueResolver` attribute | `http-kernel/Attribute/ValueResolver.php` `:19-30` | same lines |
| Resolver list, tags and priorities | `framework-bundle/Resources/config/web.php` `:60-108` | `:63-115` (adds `RequestHeaderValueResolver` at `:114-115`) |
| `NotTaggedControllerValueResolver` registered in debug only, priority -200 | `framework-bundle/Resources/config/debug.php` `:47-49`; class `http-kernel/Controller/ArgumentResolver/NotTaggedControllerValueResolver.php` `:25-60` | `debug.php` `:48-50`; class same lines |
| Compiler passes added | `framework-bundle/FrameworkBundle.php` `:161`, `:190` | `:171`, `:196` |
| `ControllerArgumentValueResolverPass` (priority sort, targeted resolvers, `kernel.debug`) | `http-kernel/DependencyInjection/ControllerArgumentValueResolverPass.php` `:33-69` | same lines |
| `RegisterControllerArgumentLocatorsPass` (tagged controllers are public, locator, `NotTagged` argument) | `http-kernel/DependencyInjection/RegisterControllerArgumentLocatorsPass.php` `:37`, `:54-58`, `:219-231` | same lines |
| `ServiceValueResolver` returns nothing for a non-string `_controller` (a closure) | `http-kernel/Controller/ArgumentResolver/ServiceValueResolver.php` `:33-53` | same lines |
| Autoconfiguration: `ValueResolverInterface`, `AbstractController`, `#[AsController]`, `#[Route]` | `framework-bundle/DependencyInjection/FrameworkExtension.php` `:756-759`, `:831-836` | `:697-700`, `:748-753` |
| `ContainerControllerResolver::instantiateController()` | `http-kernel/Controller/ContainerControllerResolver.php` `:33-53` | same lines |
| Route scalars | `http-kernel/Controller/ArgumentResolver/RequestAttributeValueResolver.php` `:25-28` (raw value) | `:26-76` (coercion and 404) |
| Backed enum from a route attribute | `BackedEnumValueResolver.php` `:55-57` (`LogicException`) | `:58-60` (`NotFoundHttpException`) |
| `RequestPayloadValueResolver`: `resolve()`, event method | `http-kernel/Controller/ArgumentResolver/RequestPayloadValueResolver.php` `:72-100`, `:102-192` | `:78-106`, `:108-209` |
| Listener priority | `RequestPayloadValueResolver.php` `:194-199` (0) | `:211-218` (-10100) |
| Query string read in `csv` | `RequestPayloadValueResolver.php` `:201-208` | `:220-227` |
| Body read: `$request->request->all() ?: $request->getContent()`, format checks, `csv` when all scalars are strings | `RequestPayloadValueResolver.php` `:210-263` (`:212`, `:247`) | `:229-288` (`:231`, `:272`) |
| `deserialize()` for a non-form body | `RequestPayloadValueResolver.php` `:254-262` | `:279-287` |
| Files merged into a form payload | not present | `RequestPayloadValueResolver.php` `:269-273`, `:303-323` |
| Upload mapping | `RequestPayloadValueResolver.php` `:265-276` | `:290-301` |
| Variadic refusal | `RequestPayloadValueResolver.php` `:83-85` | `:89-91` |
| A serializer without a decoder refuses `deserialize()` for that format | `serializer/Serializer.php` `:137-141` | same lines |
| Failure thrown as `HttpException` with `ValidationFailedException` | `RequestPayloadValueResolver.php` `:162-164` | `:178-180` |
| Default failure status: payload and upload 422, query 404 | `http-kernel/Attribute/MapRequestPayload.php` `:42`, `MapUploadedFile.php` `:29`, `MapQueryString.php` `:39` | `MapRequestPayload.php` `:45`, `MapUploadedFile.php` `:29`, `MapQueryString.php` `:42` |
| `ValidationFailedException::getValue()` | `validator/Exception/ValidationFailedException.php` `:28` | same line |
| Partial denormalization errors accessor | `serializer/Exception/PartialDenormalizationException.php` `:36` (`getErrors()`) | `:57` (`getNotNormalizableValueErrors()`; `getErrors()` deprecated at `:44-52`; `getExtraAttributesError()` at `:62`) |
| `ErrorListener` exception priorities | `http-kernel/EventListener/ErrorListener.php` `:154-157` (0 and -128) | same lines |
| `Request::getPayload()` | `http-foundation/Request.php` `:1611-1632` | `:1604-1625` |
| `JsonException` is a `RequestExceptionInterface` | `http-foundation/Exception/JsonException.php` `:19` | same line |
| `Request::createFromGlobals()` for PUT, PATCH and DELETE | `Request.php` `:298-324` (urlencoded only below PHP 8.4) | `:340-354` (always `request_parse_body()`; PHP 8.4.1 required) |
| `Request::isMethodSafe()` | `Request.php` `:1516-1519` | `:1509-1512` |
| `#[Context]` and the attribute denormalization context | `serializer/Attribute/Context.php` `:20-49`; `Normalizer/AbstractObjectNormalizer.php` `:427`, `:463`; `Normalizer/AbstractNormalizer.php` `:341` (constructor arguments), `:594` | `Context.php` `:20-49` (7.4 also has deprecated getters at `:51-73`); `AbstractObjectNormalizer.php` `:438`, `:469`; `AbstractNormalizer.php` `:342`, `:595` |
| `DateTimeNormalizer`: default format, `FORMAT_KEY`, strict and loose parsing | `serializer/Normalizer/DateTimeNormalizer.php` `:25-31`, `:113-133` | `:25-31`, `:113-139` (deprecation at `:135-137`) |
| `csv` and `xml` type conversion and `''` handling | `AbstractObjectNormalizer.php` `:566-578`, `:1129-1131` | `:347` (`ENABLE_TYPE_CONVERSION`), `:601-610`, `:860-862` |
| Property type API used at the same place | `AbstractObjectNormalizer.php` `:565` (`getBuiltinType()`) | `:600` (`TypeIdentifier`) |
| `AtLeastOneOf` returns at the first inner constraint that adds no violation; `Blank` accepts `''` and `null` | `validator/Constraints/AtLeastOneOfValidator.php` `:23-66`; `BlankValidator.php` `:29` | same lines |
| `ControllerResolver` returns `'Class::method'` for a static method when `instantiateController()` fails | `http-kernel/Controller/ControllerResolver.php` `:126-137` | same lines |
| Constraints on `''`: `Length` and `Choice` skip only `null`, `Regex` and `Email` skip `null` and `''` | `validator/Constraints/LengthValidator.php` `:30`, `ChoiceValidator.php` `:40`, `RegexValidator.php` `:33`, `EmailValidator.php` `:54` | same lines |
| Laravel `FormRequest`: `validationData()`, `failedValidation()`, redirect target, `passesAuthorization()` | `Illuminate/Foundation/Http/FormRequest.php` `:198`, `:315-322`, `:329`, `:348-355` | |
| Laravel input: body first, query merged | `Illuminate/Http/Concerns/InteractsWithInput.php` `:87-91`, `:142-147`; `Illuminate/Http/Request.php` `:486-493` | |
| Laravel normalization: `TrimStrings` and `ConvertEmptyStringsToNull` as global middleware, in this order | `Illuminate/Foundation/Configuration/Middleware.php` `:523-524`; `Foundation/Http/Middleware/TrimStrings.php` `:16-20`, `:61-74`; `ConvertEmptyStringsToNull.php` `:41-44`; `TransformsRequest.php` `:47-56` | |
| Laravel trim set | `Illuminate/Support/Str.php` `:33` (`INVISIBLE_CHARACTERS`), `:1721-1730` | |

## Deliberate exceptions

- **Route scalars are the framework's, on both lines.** 7.4 has no coercion. A component on 7.4 would otherwise get a 500 where a component on 8.1 gets a 404. The class goes away when 7.4 leaves the range.
- **Four own-named value resolvers.** Inertia, Form and FormRequest are framework concepts that Symfony has no resolver for. They use their own locators and not the argument locator, so they work for closures. `RouteScalarValueResolver` stands in for a final Symfony class.
- **The backed enum difference and the pinned-argument fallback are not shimmed.** Both need an input that the URL cannot produce, or a pinned argument with a scalar route value, and Symfony's own classes cannot be replaced there.
- **`NotTaggedControllerValueResolver` runs in every environment.** Symfony registers it in debug only.
- **`UnresolvableClosureArgumentValueResolver` is the framework's.** Symfony answers a closure with a service argument with a generic `RuntimeException` (`ArgumentResolver.php:122`). The framework says what to do.
- **A routed controller that is not a service fails at boot.** Symfony would instantiate it with `new` when its constructor has no arguments, and fail only at the first service argument.
- **Only a 422 is converted into the shared error shape.** A component that sets another `validationFailedStatusCode` gets Symfony's rendering for that status. The default of `#[MapQueryString]` is 404, as in Symfony.
- **The request serializer has a `JsonEncoder` and no `XmlEncoder`.** Symfony's default configuration has both. XML bodies are not part of the framework's wire contract (JSON and form).
- **No denormalizer for `''` to `null`.** The reasons are in the Decision section. The treatment is documented, and `AbstractFormRequest` covers the escalation.
- **Date parsing is the component's explicit choice.** `#[Context]` on the property replaces a global default.
- **Dates without a declared format follow the framework's input rule, not PHP's date parser** (amendment of 2026-12-15). Symfony, API Platform and Carbon accept `next monday` and read `11/12/2026` as November 12 because they fall through to `new DateTime()`. The framework accepts ISO 8601 only, as DRF, Jackson, Zod and OpenAPI do.
- **`AbstractFormRequest` differs from Laravel in four ways** (constraints, `#[Auth]`, failure handling, files), and its normalization is scoped to its own input instead of being global middleware.
- **`AbstractFormRequest` has no constructor.** Laravel builds a form request from the container and the request together. A Symfony service cannot take the `Request`, so `initialize()` carries it.
- **A form is a non-shared service.** Symfony Form builds a form per call. A shared form would keep state across arguments and requests.
- **The form engine is the framework's own**, with `required: false` by default, submission on any unsafe method with a flat or JSON payload, one global CSRF check and snake_case field names. Symfony Form submits a nested payload, defaults to required, and puts a CSRF token in each form.
- **Uploads use POST.** `createFromGlobals()` on 7.4 with PHP below 8.4 does not parse a multipart body for PUT, PATCH or DELETE.

## Amendment of 2026-12-15: the date input rule

The "Dates from a form" section above stays for a property that declares its format. A date property without a `datetime_format` in its context, and a date field of the form engine, now follow one rule, fixed before 2.0.0 because tightening it after the stable release would be a break.

- **Grammar.** `YYYY-MM-DD`, and `YYYY-MM-DDTHH:MM` with optional `:SS`, an optional fraction after the seconds and an optional `Z` or `±HH:MM`. Refused with a 422 field error: relative text, slash formats, a year that is not four digits, an impossible date or time, an offset on a calendar date, and a number in the body. A date-time without an offset whose time a daylight saving change skips in the input time zone is an impossible time and is refused, not moved forward; a repeated time is the first of the two; a calendar date whose 00:00 is skipped is the first instant of that day. The `@N` timestamp of a route argument (`DateTimeValueResolver`) is not input of this kind and is unchanged.
- **Machine-to-machine (request DTOs).** A date-time without an offset is refused; with one, the instant is kept. `IsoDateTimeNormalizer` applies `IsoDateParser::parseApiInput()` to a date property without `#[Field]`. A `datetime_timezone` in the context does not choose the read zone; the instant read is expressed in it, as Symfony's normalizer does.
- **Forms filled in by a person** (the form engine, what the React client posts to it, and a DTO date property declared with `#[Field]`). A date-time without an offset is read in the input time zone; with one, it is that instant. `IsoDateParser::parseFormInput()` gives the instant, and the form's `min_date`/`max_date`/`step` compare in that zone. A `#[Field]` property is a form field a person fills in even when `#[MapRequestPayload]` or `#[MapQueryString]` maps the DTO: `FieldDateInputLoader` marks it in the serializer metadata (`IsoDateTimeNormalizer::FORM_INPUT_KEY`), so `2026-12-11T10:00` with `America/Sao_Paulo` bound is 13:00Z through the form engine and through the DTO alike, whether the request is JSON or a form post. The content type of the request does not choose the rule.
- **Exceptions.** (1) A DTO date property with an explicit `#[Context]` that declares a `datetime_format` keeps Symfony's parsing of that format, with or without `#[Field]` (its time zone: amendment of 2026-12-28). (2) The `min_date`/`max_date` bounds a developer writes on a form field keep PHP's date parser for a value outside the ISO grammar (`today`), in the input time zone: they are configuration, not input.
- **Calendar dates** have no time zone; where an instant is needed it is 00:00 in the input time zone.
- **One configuration point.** The input time zone is `Shared\Contract\InputTimeZoneProviderInterface` (port class C), bound to `UtcInputTimeZoneProvider` by `FrameworkDefaults` unless the plugin, the application or the adapter binds it. The request never chooses it, and there is no other setting. The Moodle adapter can offer the user's time zone (`core_date`) and the WordPress adapter the site time zone (`wp_timezone()`); neither imposes it.
- **Output** stays RFC 3339 with an offset.

Alternatives rejected: the machine rule for a `#[Field]` DTO property (the first version of this amendment), because a form a person fills in stays human input and the client's content type must not choose the semantics; a time zone sent by the client (a header or a field), because the server would trust the client with how its own records are read; a configurable read time zone for DTOs too, because a machine caller can always send an offset and a silent guess hides a bug; keeping PHP's parser, because `11/12/2026` is read differently by a person in Brazil and by PHP.

## Amendment of 2026-12-28: one input time zone for every typed date

Two readings did not ask the bound input time zone and used the one of the server: a DTO date property that declares its format, and the date of an address that a controller receives as an argument. Somebody who typed 10:00 got another instant, according to the machine.

- Both now read a value without an offset in the zone of `InputTimeZoneProviderInterface`, UTC when nothing else is bound. A value that carries its own offset keeps it, and so does a property whose context has a `datetime_timezone`. The `@N` timestamp of a route argument has no zone and does not change.
- `DateTimeValueResolver` reads in the zone of its clock, so the framework gives it a clock in the input time zone (`InputZoneClock`). The resolver stays Symfony's.
- **Every text and list of a mapped input has a limit (amendment of 2026-12-29).** The default is the one of a form (FW-003): 10,000 characters and 1,000 items. It holds for a DTO of `#[MapRequestPayload]` or `#[MapQueryString]` and for what a form request declares, in lists, maps and objects inside them too. `Assert\Length` or `Assert\Count` with a larger `max` wins, so a property has one way to say its limit, for the validator and for the default. A smaller one does not turn the default off, because it may be of a group or of a condition that does not run. The limits are read first, and no rule runs on a value over them, nor on the object as a whole then: a rule of each item would run once for each of the items that the limit is there to refuse. Alternatives rejected: the limit in the `validator` service, because an object that the application checks by itself did not come from a request; an attribute of our own, because Symfony's two already say it.
- **A date of an address that does not exist is a 404 (second amendment of 2026-12-28).** PHP moves `2026-02-30` to March 2, so a wrong address opened the page of another day. `RouteDateValueResolver` refuses a day, an hour or a minute that is not in the calendar, and a time that a daylight saving change skips in the input time zone, before Symfony's resolver reads the value. What else Symfony accepts does not change, such as `tomorrow` or `@N`. It has the name of Symfony's resolver, so `#[MapDateTime]` finds it too.
- The adapter of a host binds the zone of the host, and the application may bind another one before it. This replaces "neither imposes it" above.
- Output, and what is already saved, do not change.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The kernel uses the Symfony `ArgumentResolver`; the list and priorities are the table above; no resolver reads a service by id from the full container | `tests/Http/ArgumentResolver/ArgumentResolverWiringTest` | coded |
| A component resolver is added by interface or by tag, with priority | `tests/Http/ArgumentResolver/ArgumentResolverExtensionTest` | coded |
| `#[ValueResolver]` pins and disables a resolver | `tests/Http/ArgumentResolver/ArgumentResolverWiringTest` (`valueResolverPinsAndDisablesAResolverPerArgument`) | coded |
| Route scalars: `06` is `6`, `abc` for an `int` is 404, `1.9` for an `int` is 404, an overflow is 404, `null` for a nullable; same on 7.4 and 8.1; on 8.1 equal to Symfony's resolver, except the fraction | `tests/Http/ArgumentResolver/RouteScalarValueResolverTest` | coded |
| `InertiaValueResolver` returns the entry point, also for a closure | `tests/Http/ArgumentResolver/InertiaValueResolverTest` | coded |
| `FormValueResolver`: new instance per resolution, hydrate and validate on an unsafe method, empty form on a safe one, near miss for an unregistered form | `tests/Http/ArgumentResolver/FormValueResolverTest` | coded |
| `FormRequestValueResolver`: service with dependencies, `initialize()`, `validate()`, near miss | `tests/Http/ArgumentResolver/FormRequestValueResolverTest` | coded |
| A form that is invalid stays in its state and does not throw | `tests/Http/FormSubmissionKernelTest` | coded |
| `#[MapRequestPayload]` reads the body only; `#[MapQueryString]` reads the query only; snake_case names; `#[SerializedName]` wins; JSON, form and 415 for XML | `tests/Http/ArgumentResolver/MapRequestPayloadParityTest`, `tests/Http/ArgumentResolver/MapQueryStringParityTest` | coded |
| `#[MapUploadedFile]` maps a named upload and a list | `tests/Http/ArgumentResolver/MapUploadedFileTest` | coded |
| `SerializerFactory::create()` takes encoders; the request serializer decodes JSON and refuses XML with 415; the Inertia serializer has none | `tests/Http/Serializer/SerializerFactoryTest` | coded |
| `InertiaValueResolver` resolves only classes tagged `middag.inertia_entry` | `tests/Http/ArgumentResolver/InertiaValueResolverTest` (`taggedOnly`) | coded |
| The mapping gives the same result on 7.4 and 8.1, apart from the listed differences | `tests/Http/ArgumentResolver/MapRequestPayloadParityTest`, `tests/Http/ArgumentResolver/MapQueryStringParityTest` (the case table of Symfony's `RequestPayloadValueResolverTest` on 7.4 and 8.1) | coded |
| A 422 from `#[Map*]` is the JSON 422 body, or the Inertia flash and a 303 back; another status passes through; a 400 is not converted | `tests/Http/EventListener/ValidationFailedListenerTest` | coded |
| The 422 body and the stored errors have the same messages | `tests/Http/Validation/ValidationErrorBagTest` | coded |
| A form date with `#[Context]` maps without a deprecation on 8.1; a date outside the format is a field error | `tests/Http/ArgumentResolver/DateFormatMappingTest` | coded |
| The date input rule: each accepted format and each refused case (relative text, slash, short year, impossible date or time, number, offset on a calendar date, a form time skipped by a daylight saving change); a DTO date-time without an offset is a 422 and one with an offset is that instant; a form value without an offset is read in the bound input time zone (`2026-12-11T10:00` in `America/Sao_Paulo` is 13:00Z); a header, query parameter or field never changes the zone; the form and the DTO give the same instant for the same input with an offset; a `#[Field]` DTO date-time without an offset is read in the input time zone (the same instant as the form engine, JSON and form post), a plain property of the same DTO is a 422, and a `#[Field]` property with a declared format keeps Symfony's parsing | `tests/Shared/Date/IsoDateParserTest`, `tests/Http/ArgumentResolver/DateInputRuleTest`, `tests/Form/FormDateInputTimeZoneTest` | coded |
| A required property with only spaces is refused, the text is not changed, and a password keeps its spaces | `tests/Http/Validation/VisibleTextNotBlankValidatorTest` | coded |
| A DTO date with a declared format and the date of an address are read in the input time zone, UTC when none is bound; an offset in the value and a `datetime_timezone` win | `tests/Http/ArgumentResolver/DateInputRuleTest` | coded |
| A date or a time of an address that does not exist is a 404, with and without `#[MapDateTime]` | `tests/Http/ArgumentResolver/DateInputRuleTest` | coded |
| `?string` from a form is `''`; `?int`, `?float` and `?DateTimeImmutable` from `''` are `null`; JSON `''` stays `''`; `AtLeastOneOf([Blank, Length(min: 3)])` accepts `''` and `null` and refuses `ab` | `tests/Http/ArgumentResolver/EmptyStringMappingTest` | coded |
| A text and a list with no declared limit stop at 10,000 characters and 1,000 items, in a DTO of a body or of a query string and in a form request, at any depth; a declared limit wins | `tests/Http/Validation/InputLimitsTest` | coded |
| `AbstractFormRequest`: `''` becomes `null` and the result validates | `tests/Http/Request/AbstractFormRequestTest` | coded |
| `AbstractFormRequest`: query and body are merged and the body wins; trim runs before `''` to `null`; password keys are not trimmed; nested arrays; files are not input | `tests/Http/Request/AbstractFormRequestInputTest` | coded |
| `AbstractFormRequest`: malformed JSON is a 400, an empty body falls back to the query | `tests/Http/Request/AbstractFormRequestTest` | coded |
| Every controller is a tagged service; discovery, `#[AsController]`, `#[Route]` and `ControllerInterface` add the tag | `tests/Kernel/ControllerRegistrationTest` | coded |
| A routed controller that is not a service fails at route load, with a `LogicException` that names the class (the load-time check, not the resolver's); a static action fails the same way | `tests/Http/Routing/UnregisteredControllerTest` (`unregisteredClass`, `staticAction`) | coded |
| The controller resolver refuses an unregistered class (the clause lives in FW-001); a static action never reaches the resolver because the route loader refuses it | `tests/Http/Controller/LocatorControllerResolverTest` | coded |
| A service argument reaches an action through the argument locator; a closure or an unregistered controller with a service argument is an explicit `LogicException` that names the class and the argument; a closure with `#[Map*]`, the request and route values works | `tests/Http/ArgumentResolver/ServiceArgumentRegistrationTest` | coded |
| Argument resolution runs after the access gate: a refused request is not parsed | `tests/Http/ArgumentResolver/ArgumentResolverWiringTest` (`aRequestRefusedOnKernelControllerNeverReachesAnyResolverOrParsesTheBody`) | coded |
| The form engine: `required` is false by default, `NotBlank` makes a field required | `tests/Form/FormValidatorTest` | coded |
| Hydrate, validate and read the declared fields of a form | `tests/Form/AbstractFormTest` | coded |
| `#[Field]` names follow `#[SerializedName]`, then snake_case | `tests/Form/FieldSchemaReaderTest` (`testSerializedNameWinsThenSnakeCaseAndMapRequestPayloadReadsTheSameName`) | coded |

## Consumer impact

- **middag-io/moodle:**
  - its controllers receive a `Request` and mapped DTOs through the Symfony resolver. No Moodle-specific resolver is needed. `Request::createFromGlobals()` already gives the body of a urlencoded PUT, PATCH or DELETE;
  - controllers are registered by discovery with the tag. A controller built by hand in an entry file is registered as a service instead;
  - the moodleform path does not use a DTO. A DTO read from a moodleform post follows the `?string` treatment above;
  - uploads use POST.
- **middag-io/wordpress:**
  - WordPress applies magic quotes to `$_GET`, `$_POST`, `$_COOKIE` and `$_SERVER`. The adapter builds its `Request` in one place, from the superglobals after `wp_unslash`, and uses that factory in the admin registrar, the router and the shared props. A parity test posts an apostrophe and a backslash in a urlencoded form and reads them unchanged. JSON bodies are not affected;
  - the REST kernel converts the `WP_REST_Request` into an HttpFoundation `Request`: route parameters go to the attributes, the body comes from `get_body()` or `get_json_params()`, and the action arguments are resolved by the same `ArgumentResolver`. A REST controller therefore uses `#[MapRequestPayload]`, `#[MapQueryString]`, FormRequest and Form like an admin controller. The `permission_callback` and the `WP_REST_Response` envelope are documented adapter exceptions;
  - the component factories for forms and form requests need nothing else: they are discovered and tagged.
- **Demo:**
  - `domain/` uses `#[MapRequestPayload]`, `#[MapQueryString]` and `AbstractFormRequest` on all three targets, with the same DTO classes;
  - date properties carry `#[Context(denormalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]`;
  - form-backed optional text fields use the `?string` treatment, or a form request;
  - the E2E suite posts a DTO with a validation error on each target and sees the 303 flash on a browser request and the 422 body on a JSON request.
- **Boilerplates:**
  - controllers are discovered or carry `#[AsController]`, so they are tagged services. A controller never reads a service by id;
  - a closure route handler takes no services;
  - the WordPress boilerplate ships the single request factory with `wp_unslash`;
  - both show one `#[MapRequestPayload]` action, one form request action and one form action.

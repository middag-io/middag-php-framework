---
title: 'Capability requirement declaration scope'
status: accepted
date: 2026-12-02
last-updated: 2026-12-04
lang: en
domains: [framework, http, security]
deciders: [leadership]
decision: 'A joined capability requirement carries the scope of the #[Auth] that declared it in its own field; its options hold only what the requirement states; the framework resolves the checked scope as one pair, and refuses mixed sources.'
related: [FW-002, FW-015, FW-020, FW-024]
enforced_by:
  mdgstan: []
  docs: []
---

# FW-018: Capability requirement declaration scope

## Context

The access listener joins every `#[Auth]` on an action's path (FW-002, FW-020). Each declaration brings its own `context` and `instanceId`, and its requirements must keep that scope when they are joined with the requirements of other declarations.

A requirement has three sources of scope: what the requirement states, what its capability definition states (`capabilityOptions()`), and the scope of the declaration that carried it. If the join wrote all three into the requirement's `options` array, an adapter that reads a requirement could not tell where each value came from. It needs to know:

- to apply a precedence between them: what the requirement states wins over its definition, and the definition wins over the declaration scope;
- to refuse a check whose context level and instance id come from different sources (a declaration scoped to one module and a definition at course level would produce a course check on a module id).

With one merged array neither can be done, so an adapter either guesses or picks a fixed order that is wrong for some declarations. Both are authorization bugs. Leaving the precedence to each adapter would repeat the problem: two adapters would resolve the same requirement differently.

Three designs were weighed:

1. Merge the sources into one array and document a fixed precedence. Rejected: the precedence cannot be applied once the sources are merged.
2. Mark merged keys with a prefix or a side list inside `options`. Rejected: `options` is free-form for adapters, so a reserved key is a convention a consumer can collide with, and it keeps three sources in one place.
3. Carry the declaration scope in a typed field of the requirement, filled only by the join; keep `options` to what the requirement states; resolve the checked scope in the framework. Chosen.

## Decision

### The declaration scope

- `DeclarationScope` is a final readonly value with `?string $context` and `?int $instanceId`, each null when the declaration did not set it. Null never means "take the value from another declaration" or from the joined string surface (`Auth::$context` and `Auth::$instanceId` after the join). What a null field leads to follows from the rules of the checked scope below:
  - with a null `context`, the declaration sets no level, and the default `system`/`0` applies only when no source sets a level;
  - a declaration with a `context` other than `system` and a null `instanceId` is a refusal (rule 2), never `<context>`/`0`;
  - a declaration with an `instanceId` and a null `context` is a refusal (rule 3) when the level comes from the default.
- `CapabilityRequirement` carries the declaration scope, read through the accessor `declarationScope(): ?DeclarationScope`; the requirement stays immutable from outside. Its constructor does not accept the scope: only the join of `AccessRequirementReader` (FW-020) sets it, through an `@internal` method (`withDeclarationScope()`), from the `#[Auth]` that brought the requirement, replacing any scope the requirement had. A requirement cannot claim a scope. Outside the join (a requirement built by a consumer), the scope is null.
- `CapabilityRequirement::from()` with a requirement, and `withOptions()`, keep the requirement's declaration scope.
- The join writes no `contextlevel` or `instanceid` into `options`.

### Options and the definition

- `options` holds only what the requirement states. `CapabilityRequirement::from()` with a definition object does not merge the definition's `capabilityOptions()` into `options`; the definition stays on the requirement.
- An adapter reads the definition's options at the definition level of the order below, for a definition object and, once it has built it, for a definition class alike.
- The option keys for the scope are `contextlevel` and `instanceid`, in a requirement's `options` and in a definition's `capabilityOptions()`. A definition that uses another key (`context`, for one) states no scope.

### The checked scope, resolved in the framework

`CapabilityRequirement::scope(?CapabilityDefinitionInterface $definition = null): ?RequirementScope` resolves the scope to check. `$definition` is the definition an adapter built from a definition class; it defaults to the requirement's definition object. `RequirementScope` is a final readonly value with `string $context` and `int $instanceId`.

The sources, from highest to lowest: (1) the requirement's `options`, (2) the definition's options, (3) the declaration scope, (4) the default, `system` and `0`.

1. The context level and the instance id are resolved as one pair, from the highest source that sets `contextlevel` (for the declaration scope: a non-null `context`). If no source sets it, the pair is the default.
2. The instance id comes from that same source. If that source sets no instance id, a `system` level takes `0`, and any other level is a refusal.
3. A source that sets `instanceid` without `contextlevel`, and is higher than the source the level comes from (the default included), is a refusal.
4. A level that is not a non-empty string, or an instance id that is not a non-negative integer (an integer string counts), is a refusal.
5. A refusal is `null`. The adapter denies the requirement; it never falls back to another scope.

Whether a level name exists on the host is the adapter's check: an unknown level is denied there.

### De-duplication

The join keeps one requirement per identity. The identity is the reference key and host, the definition class (of the object or the class string), the definition object's options, the requirement's options and its declaration scope. Two definition objects with one key and different options, or one capability declared under two scopes, are checked separately.

## Symfony/Laravel reference

Versions: `symfony/security-core` 7.4.25 and 8.1.13, `symfony/security-http` 7.4.24 and 8.1.12, `laravel/framework` 13.45.0.

| Our piece | Symfony / Laravel name | 7.4 | 8.1 | Behaviour that differs between 7.4 and 8.1 |
|---|---|---|---|---|
| The checked scope plays the part of the check's subject | `AuthorizationCheckerInterface::isGranted($attribute, $subject)` | `security-core` `Authorization/AuthorizationCheckerInterface.php:27` | `Authorization/AuthorizationCheckerInterface.php:27` | 8.1 declares the `AccessDecision` third parameter in the signature; 7.4 has it as a commented signature |
| The declaration carries the subject | `IsGranted::$subject` | `security-http` `Attribute/IsGranted.php:40` | `Attribute/IsGranted.php:40` | none |
| One decision per attribute and subject | `VoterInterface::vote()` | `security-core` `Authorization/Voter/VoterInterface.php:39` | `Authorization/Voter/VoterInterface.php:39` | 8.1 adds the optional `Vote` parameter |
| Every ability must pass, with arguments | `Illuminate\Auth\Access\Gate::check()` | `Auth/Access/Gate.php:350-355` | same (one Laravel version) | not applicable |

## Deliberate exceptions

- **The scope is a typed value, not a free subject.** Symfony and Laravel pass an arbitrary object or array to the check. The framework passes a context level and an instance id, because the hosts it serves (Moodle contexts, WordPress objects) are addressed that way, and because a typed pair can be validated in one place.
- **The framework resolves the scope, and the adapter only checks it.** Symfony leaves the meaning of the subject to each voter. A shared resolution rule is what keeps two adapters from reading one requirement differently.
- **A mixed-source scope is refused with `null`, not an exception.** The adapter denies the requirement. A refusal is an authorization outcome, and an exception would reach the exception renderer as a server error.
- **`options` stays free-form.** Adapters put their own keys there. Only `contextlevel` and `instanceid` have meaning for the scope, and a definition that uses another key (`context`, for one) states no scope.
- **Whether a level name exists is the adapter's check.** The framework does not know the host's levels, so an unknown level is denied by the adapter.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| The join sets the declaration scope and never writes it into `options` | tests/Http/AuthResolutionTest (eachRequirementKeepsTheScopeOfItsOwnDeclarationApartFromItsOptions) | coded |
| An undeclared context or instance id stays null in the scope | tests/Http/AuthResolutionTest (aDeclarationWithoutContextOrInstanceIdLeavesBothNullInTheScope) | coded |
| The constructor takes no declaration scope; `from()` and `withOptions()` keep it | tests/Http/Auth/CapabilityRequirementTest | coded |
| `options` holds only what the requirement states | tests/Http/Auth/CapabilityRequirementTest | coded |
| `scope()` resolves the pair and refuses mixed sources | tests/Http/Auth/CapabilityRequirementScopeTest | coded |
| The identity covers host, definition, options and scope | tests/Http/AuthResolutionTest (theSameCapabilityUnderTwoScopesIsKeptOncePerScope) | coded |
| A repeated `#[Auth]` on one target keeps one scope per declaration | tests/Http/Security/RepeatedAuthScopeTest (repeatedDeclarationsKeepTheirOwnScopes) | implemented |
| The shared conformance kit refuses a requirement whose scope sources are mixed (`UnknownCapabilityDeniesConformanceTestCase::aRequirementWithMixedScopeSourcesIsDenied`, FW-024) | tests/Conformance/UnknownCapabilityDeniesTest | implemented |

## Consumer impact

**middag-io/moodle**

- Both branches of its requirement check (a requirement with a key, and a definition-class requirement) read the scope through `scope()`, passing the built definition for a definition class, and deny on `null`.
- The joined string surface (`Auth::$context`, `Auth::$instanceId`) is not a fallback for a requirement that carries a declaration scope.
- An ancestor without a scope under a scoped child is checked at `system`/`0`. The Moodle test `tests/Http/Controller/RequirementScopeTest (anAncestorWithoutAScopeIsCheckedAtSystem)` proves it.

**middag-io/wordpress**

- The REST kernel reads `#[Auth]` through `AccessRequirementReader` (FW-020), so its requirements carry the declaration scope as the standalone and Moodle ones do.
- The instance id of a definition object comes from the definition's options, not from the requirement's `options`.
- A definition that states its scope under another key (`context`) states none until it uses `contextlevel`.

**Demo**

- The shared `domain/` declares capabilities with `#[Auth]` and states scope through `context` and `instanceId`, or in the definition. It reads no `contextlevel` or `instanceid` from a requirement's `options`.

**Boilerplates**

- Capability definitions state their scope with `contextlevel` and `instanceid` in `capabilityOptions()`.
- A declaration with a `context` other than `system` sets its `instanceId`, because the framework refuses `<context>/0`.

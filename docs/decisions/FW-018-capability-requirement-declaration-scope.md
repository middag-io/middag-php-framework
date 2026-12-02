---
title: 'Capability requirement declaration scope'
status: accepted
date: 2026-12-02
last-updated: 2026-12-02
lang: en
domains: [framework, http, security]
deciders: [leadership]
decision: 'A joined capability requirement carries the scope of the #[Auth] that declared it in its own field; its options hold only what the requirement states; the framework resolves the checked scope as one pair, and refuses mixed sources.'
related: [FW-002, FW-015]
supersedes: []
superseded_by: null
enforced_by:
  mdgstan: []
  docs: []
---

# FW-018: Capability requirement declaration scope

## Context

The kernel joins every `#[Auth]` on an action's path (FW-002). Each declaration brings its own `context` and `instanceId`, and its requirements must keep that scope when they are joined with requirements of other declarations.

Until now the join wrote that scope into the requirement's `options`, under `contextlevel` and `instanceid`, unless the requirement already set them. A definition object also had its own `capabilityOptions()` merged into `options` when the requirement was built. By the time an adapter read a requirement, three sources shared one array: what the requirement states, what its capability definition states, and the scope of the declaration that carried it. The join also wrote the attribute defaults (`system` and `0`) when the declaration set neither.

An adapter that authorizes a requirement needs to know where each value came from:

- to apply a precedence between them: what the requirement states wins over its definition, and the definition wins over the declaration scope;
- to refuse a check whose context level and instance id come from different sources (a declaration scoped to one module and a definition at course level produce a course check on a module id).

With one merged array neither can be done, so an adapter either guesses or picks a fixed order that is wrong for some declarations. Both are authorization bugs. Leaving the precedence to each adapter would repeat the problem: two adapters would resolve the same requirement differently.

## Considered Options

1. Keep the merged array and document a fixed precedence. Rejected: the precedence cannot be applied once the sources are merged.
2. Mark merged keys with a prefix or a side list inside `options`. Rejected: `options` is free-form for adapters; a reserved key is a convention that a consumer can collide with, and it keeps three sources in one place.
3. Carry the declaration scope in a typed field of the requirement, filled only by the kernel join; keep `options` to what the requirement states; resolve the checked scope in the framework. ← chosen

## Decision

### The declaration scope

- `DeclarationScope` is a final readonly value with `?string $context` and `?int $instanceId`, each null when the declaration did not set it. Null never means "take the value from another declaration" or from the joined string surface (`Auth::$context` and `Auth::$instanceId` after the join, `setRequireCapabilities()`). What a null field leads to follows from the rules of the checked scope below:
  - with a null `context`, the declaration sets no level, and the default `system`/`0` applies only when no source sets a level;
  - a declaration with a `context` other than `system` and a null `instanceId` is a refusal (rule 2), never `<context>`/`0`;
  - a declaration with an `instanceId` and a null `context` is a refusal (rule 3) when the level comes from the default.
- `CapabilityRequirement` gains the declaration scope, read through the accessor `declarationScope(): ?DeclarationScope`; the requirement stays immutable from outside. Its constructor does not accept the scope: only the kernel join sets it, through an `@internal` method (`withDeclarationScope()`), from the `#[Auth]` that brought the requirement, replacing any scope the requirement had. A requirement cannot claim a scope. Outside the join (a requirement built by a consumer, or read by an adapter that does not run the join, such as a host kernel that reads `#[Auth]` itself), the scope is null, and such an adapter uses the declaration it read.
- `CapabilityRequirement::from()` with a requirement, and `withOptions()`, keep the requirement's declaration scope.
- The join no longer writes `contextlevel` or `instanceid` into `options`.

### Options and the definition

- `options` holds only what the requirement states. `CapabilityRequirement::from()` with a definition object no longer merges the definition's `capabilityOptions()` into `options`; the definition stays on the requirement.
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

### Release

- No compatibility path: adapters that read the scope or a definition's options from `options` move to `declarationScope()`, `scope()` and the definition in the same release candidate.
- The shape of `options` changes in `2.0.0-rc.4`. An adapter built for `2.0.0-rc.3` that resolves `2.0.0-rc.4` would read no scope and check at its default. Adapters therefore require `^2.0.0-rc.4` from their first release that reads `declarationScope()`, and earlier release candidates get no fix.

## Consequences

- (+) Each source is readable on its own, and one rule in the framework resolves them, so every adapter checks the same scope for the same requirement.
- (+) A requirement whose level and instance come from different sources is refused instead of checked on the wrong object.
- (+) A definition object and a definition class reach adapters the same way.
- (−) The Moodle adapter changes: both branches of its requirement check (a requirement with a key, and a definition-class requirement) read the scope through `scope()`, with the built definition for a definition class, and deny on null. The joined string surface is no longer a fallback for a requirement that carries a declaration scope.
- (−) The WordPress REST kernel reads `#[Auth]` itself and does not run the join, so `declarationScope()` is null there and it keeps using each declaration's `instanceId`. Its change is the definition level: the instance id of a definition object comes from the definition's options, no longer from `options`.
- (−) Definitions that state their scope under another key (`context`) state none until they use `contextlevel`.
- (−) Code that read `contextlevel` or `instanceid` from a joined requirement's `options` reads nothing there now.
- Docblocks that describe the old stamp change with the code: `Auth`, `HttpKernel::resolveAuth()`, `CapabilityRequirementAwareInterface` and `CapabilityRequirement`.

## Enforcement

| Decision clause | Verification | State |
|---|---|---|
| Join sets the declaration scope, never in `options` | test `tests/Http/AuthResolutionTest.php` | coded |
| Undeclared context or instance id stays null in the scope | test `tests/Http/AuthResolutionTest.php` | coded |
| The constructor takes no declaration scope; `from()` and `withOptions()` keep it | test `tests/Http/Auth/CapabilityRequirementTest.php` | coded |
| `options` holds only what the requirement states | test `tests/Http/Auth/CapabilityRequirementTest.php` | coded |
| `scope()` resolves the pair and refuses mixed sources | test `tests/Http/Auth/CapabilityRequirementScopeTest.php` | coded |
| Identity covers host, definition, options and scope | test `tests/Http/AuthResolutionTest.php` | coded |
| An ancestor without a scope under a scoped child is checked at `system`/`0` | test in the Moodle adapter (`tests/Http/Controller/`) | planned |

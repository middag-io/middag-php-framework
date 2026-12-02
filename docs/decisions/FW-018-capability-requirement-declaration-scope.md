---
title: 'Capability requirement declaration scope'
status: accepted
date: 2026-12-02
last-updated: 2026-12-02
lang: en
domains: [framework, http, security]
deciders: [leadership]
decision: 'A joined capability requirement carries the scope of the #[Auth] that declared it in its own field; its options hold only what the requirement states.'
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
- to refuse a check whose context level and instance id come from different sources (a declaration scoped to one module and a definition at course level produce a course check on a module id);
- to tell a declared `system` from a default.

With one merged array none of these can be done, so an adapter either guesses or picks a fixed order that is wrong for some declarations. Both are authorization bugs.

## Considered Options

1. Keep the merged array and document a fixed precedence. Rejected: the precedence the adapters need cannot be expressed once the sources are merged.
2. Mark merged keys with a prefix or a side list inside `options`. Rejected: `options` is free-form for adapters; a reserved key is a convention that a consumer can collide with, and it keeps three sources in one place.
3. Carry the declaration scope in a typed field of the requirement, filled only by the kernel join, and keep `options` to what the requirement states. ← chosen

## Decision

- `CapabilityRequirement` gains a readonly field `declarationScope` of type `?DeclarationScope`. `DeclarationScope` is a final readonly value with `?string $context` and `?int $instanceId`. Each is null when the declaration did not set it: the attribute defaults are not written into the scope.
- The kernel join sets `declarationScope` on every requirement it collects, from the `#[Auth]` that brought it, and replaces any scope the requirement already had: a requirement cannot claim a scope. Outside the join (a requirement built by a consumer or a test), the field is null.
- The join no longer writes `contextlevel` or `instanceid` into `options`.
- `options` holds only what the requirement states. `CapabilityRequirement::from()` with a definition object no longer merges the definition's `capabilityOptions()` into `options`; the definition stays on the requirement and adapters read its options from it, as they already do for a definition class.
- The join's de-duplication counts the declaration scope as part of a requirement's identity: the same capability declared under two scopes is checked under both.
- Adapters authorize with this order: the requirement's `options`, then its definition's options, then the declaration scope, then the adapter's own default. Each adapter decides, and documents, how it refuses values that come from different sources.
- No compatibility path: adapters that read the scope from `options` move to `declarationScope` in the same release candidate.
- The shape of `options` changes in `2.0.0-rc.4`. An adapter built for `2.0.0-rc.3` that resolves `2.0.0-rc.4` would read no scope and check at its default. Adapters therefore require `^2.0.0-rc.4` from their first release that reads `declarationScope`, and earlier release candidates get no fix.

## Consequences

- (+) Each source is readable on its own, so adapters can apply a precedence and refuse mixed scopes.
- (+) A declared `system` scope is distinct from no scope.
- (+) A definition object and a definition class reach adapters the same way.
- (−) Adapters change: the Moodle adapter applies the order above and refuses a level and an instance from different sources; the WordPress adapter reads the instance id from `declarationScope` instead of `options`.
- (−) Code that read `contextlevel` or `instanceid` from a joined requirement's `options` reads nothing there now and has to read `declarationScope`.

## Enforcement

| Decision clause | Verification | State |
|---|---|---|
| Join sets the declaration scope, never in `options` | test `tests/Http/AuthResolutionTest.php` | coded |
| Undeclared context or instance id stays null in the scope | test `tests/Http/AuthResolutionTest.php` | coded |
| A requirement cannot claim a scope through the join | test `tests/Http/AuthResolutionTest.php` | coded |
| `options` holds only what the requirement states | test `tests/Http/Auth/CapabilityRequirementTest.php` | coded |
| Scope is part of the join's de-duplication | test `tests/Http/AuthResolutionTest.php` | coded |

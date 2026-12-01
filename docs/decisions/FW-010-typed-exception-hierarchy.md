---
title: 'One framework exception family that carries the HTTP status'
status: accepted
date: 2026-04-05
last-updated: 2026-11-04
lang: en
domains: [framework, exceptions]
deciders: [leadership]
decision: 'Every failure crosses layers as a MiddagException carrying its HTTP status; foreign exceptions are wrapped at the edge.'
related: [FW-002, FW-003]
supersedes: []
superseded_by: null
enforced_by:
  mdgstan: []
  docs: []
---

# FW-010: One framework exception family that carries the HTTP status

## Context

The kernel has to turn any failure into the right HTTP response without a growing chain of type checks. Callers and log readers need to see what kind of failure happened, whatever host the code runs on.

## Considered Options

1. A type-check chain at the kernel, with no fixed hierarchy.
2. Extend a host or library exception base, such as Moodle's or Symfony's.
3. Let foreign exceptions, such as driver errors, cross layer boundaries unwrapped.
4. A single framework-owned root, which depends on nothing but PHP, where each subclass fixes its HTTP status. Foreign exceptions are wrapped at the boundary and keep the original as `previous`. ← chosen

## Decision

Every failure that crosses a layer is a subclass of `MiddagException`, which extends only PHP's native runtime exception and reports its own HTTP status. The kernel maps a failure to a response by reading that status. Anything else becomes a generic server error, and 5xx detail never reaches the user. A foreign exception is wrapped into the matching framework exception at the boundary where it is caught, keeping the original as `previous`. Which layer may throw which subclass lives in the reference.

## Consequences

- (+) Adding a new exception type never touches the kernel.
- (+) The hierarchy has no dependency on any host or vendor.
- (+) The Moodle adapter follows the rule: its exceptions (`MoodleAdapterException` and the others under `middag-php-moodle` `src/Exception/`) extend `MiddagInfrastructureException`, so the kernel reads their status like any other framework exception.
- (−) The WordPress adapter does not follow the rule yet. Its base `WordPressAdapterException` extends `RuntimeException`, and `SettingsRenderException` and `HookRegistrationException` extend `InvalidArgumentException` (`middag-php-wordpress` `src/Exception/`). The kernel maps them to a generic server error.
- (−) The host database adapters do not yet wrap host failures. The Moodle connection adapter lets the host's `dml_exception` propagate, and the WordPress one throws its own `RuntimeException` subclass. Only `PdoConnectionAdapter` wraps a driver failure into `MiddagPersistenceException`, keeping the original as `previous`.
- (−) The per-layer throw rules and the wrapping rule are not checked by any tool; they are normative guidance applied in review.

## Enforcement

| Decision clause | Verification | State |
|---|---|---|
| Single root; each subclass fixes its status | test `tests/Exception/ExceptionHierarchyTest.php` | coded |
| Every exception class declared in `src/` extends the root | test `tests/Architecture/ExceptionRootTest.php` | coded |
| Per-layer throw restrictions; wrapping at the boundary | normative guidance checked in review, not by tooling | review |
| Status table, per-layer matrix, anti-patterns | doc `docs-middag-dev:docs/framework/reference/exception-hierarchy.md` | coded |

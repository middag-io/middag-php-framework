---
title: 'The entry rule of 2.0.0: what may still enter before the cut'
status: accepted
date: 2026-12-17
last-updated: 2026-12-17
lang: en
domains: [framework]
deciders: [leadership]
decision: 'A proposal enters 2.0.0 only if it serves a goal of the release and is put on the 2.0.0 scope list by an explicit decision; nothing already known is deferred to 2.x, which is maintenance; nothing leaves the framework before the cut; after the cut a new configuration key needs a real request, and optional or satellite packages wait for the next MAJOR.'
related: [FW-020, FW-021, FW-023, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/explanation/overview.md, docs-middag-dev:docs/libraries/reference/versioning-and-compatibility.md]
  tests: []
---

# FW-026: The entry rule of 2.0.0: what may still enter before the cut

## Context

`2.0.0` is the first stable release of the library family. From it a MINOR never breaks, a removal leaves only in a MAJOR, and the public surface is the one listed in `API-STABILITY.md` (FW-024). A release with that promise is cut once: what is in it is supported for the whole of v2, and what is left out either waits for the next MAJOR or is never possible without a break.

Work keeps arriving while the release is being closed: a port that would be nicer with one more option, a package someone would rather make optional, a configuration key that would help one application. Judged one at a time, each of those proposals looks small and reasonable, and the release never closes. Judged against a written rule, most of them answer themselves.

The rule below has been applied since the first records of this series; it existed only as a working agreement and was not citable from a pull request or from an issue. This record states it in full so that a review can point at it, and so that a contributor outside the team can see which proposals have a chance of entering `2.0.0` and which do not.

The goals of `2.0.0` the rule refers to are:

- a closed `@api` contract (FW-024);
- Symfony behaviour where Symfony is used;
- security by default, proved by tests (FW-020, FW-021, FW-023, FW-025);
- quality gates in CI (middag-io/middag-php-framework#254);
- one stable release of the whole family;
- two install paths on Moodle;
- the reference design published.

## Decision

Until the `2.0.0` cut, the four clauses below decide what may still enter the framework. They hold for this repository and are cited by the records that depend on them.

### A proposal enters only if it serves a goal

A proposal enters only if it serves a goal of `2.0.0` and is put on the `2.0.0` scope list by an explicit decision. Serving a goal is not enough on its own: the proposal is on the list or it is not in the release. There is no implicit entry, and no proposal enters because the change is small or because the code already exists.

### Nothing known is deferred

What is already known to belong in v2, or carries a break risk, is not deferred to `2.x`. `2.x` is maintenance: fixes and additive MINOR changes, under the rules of [Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility). A known break that is postponed does not become cheaper after the cut; it becomes impossible until the next MAJOR. So a break that is known is taken before the cut or it is not taken in v2 at all.

### Nothing leaves the framework before the cut

The console, the scheduler and the rate limiter stay in the framework, unchanged. FW-023 records them under "Revisit at the next MAJOR": making a required package optional is itself a break, so removing a feature in a hurry before the cut would buy a smaller install at the price of the promise the release exists to make.

### After the cut

- A new configuration key only on a real request. Not for a use that might appear; a key that is added is supported for the whole of v2.
- Optional or satellite packages only for the next MAJOR (FW-023), where moving a required package to `suggest` or to its own package is allowed to break.

## Consequences

- **For a proposal during the close.** The question asked in review is which goal of `2.0.0` the proposal serves and whether it is on the scope list, not whether the change is small. A proposal that serves no goal is closed with this record cited, and stays open as a candidate for the next MAJOR.
- **For a known break.** It is brought forward, not postponed. A record that leaves a break for later states it under a "Revisit at the next MAJOR" section, as FW-023 does, so that the next MAJOR has the list.
- **For `2.x`.** The branch carries fixes and additive MINOR changes only. No entry of this rule creates work in `2.x` that was foreseen before the cut.
- **For the install footprint.** It stays as it is for the whole of v2: the console, the scheduler and the rate limiter ship with the framework. An application that does not want the standalone rate limiter turns it off through the composition (FW-025); the packages are still installed.
- **For configuration.** The key set is closed at the cut and grows only on a real request, so an application cannot count on a key arriving in a MINOR because it would be convenient.
- **For this record.** It governs the close of `2.0.0`. Once `2.0.0` is released, its first two clauses have done their work and the two "after the cut" clauses continue to hold for the whole of v2; the next MAJOR revisits FW-023 and, with it, this record.

## Scope of this record

This record decides what may enter, not what the release contains: the scope list itself, the schedule and the state of each item live outside the records, and the public view of the design is on the [framework overview](https://docs.middag.dev/framework/explanation/overview) on the hub. It adds no check to CI and no test; it is enforced in review, by being cited.

---
title: 'Output sanitized by default; opt out with #[TrustedOutput]'
status: accepted
date: 2026-04-04
last-updated: 2026-12-04
lang: en
domains: [framework, content]
deciders: [leadership]
decision: 'Output is sanitized by default; a framework-owned #[TrustedOutput] marker opts out and adapters honour it.'
related: [FW-015]
enforced_by:
  mdgstan: []
  docs: []
---

# FW-009: Output sanitized by default; opt out with #[TrustedOutput]

## Context

Code that produces markup for a host page (a text-macro or shortcode handler is the typical case) needs one safety posture across hosts. A small number of handlers really do need to emit structured HTML. The escaping itself happens in the host, so the framework can only declare intent.

| Design | Why not |
|---|---|
| Output trusted by default | One forgotten escape is an XSS hole, on every host. |
| A trust marker defined by each adapter | The same handler would mean different things on each host. |
| A shortcode or macro engine shipped in the framework | Whether a host offers macro syntax is the plugin's choice, and the framework would own a parser for it. |
| Output sanitized by default, one framework-owned attribute as the only opt-out, honoured by adapters; macro engines are not a framework decision | Chosen. |

## Decision

- Output is sanitized by default. The host adapter sanitizes what a handler returns before it reaches the page, with the host's own sanitizer.
- A handler that has to emit trusted markup declares it with `Middag\Framework\Shared\Attribute\TrustedOutput` (`@api`, `final readonly`, targets class, function and method). Responsibility for XSS then moves to that handler's author: the handler escapes everything that comes from the content author or the request.
- The framework owns the marker and applies it nowhere. Each host adapter reads it and skips its sanitizer for a marked handler. The marker has no arguments and no levels: a handler is trusted or it is not.
- The framework ships no shortcode or macro engine and no class that parses macro syntax. Whether a host offers one is an adapter or plugin decision.
- A host that wants macro syntax over prose content builds it in its adapter and applies the same marker to its handlers.

## Symfony/Laravel reference

Packages: `symfony/html-sanitizer` v7.4.25 and v8.1.13, `illuminate/*` v13.45.0. `symfony/html-sanitizer` is in neither vendor tree, so it was installed from the same release lines in a scratch directory to open these lines. Twig's auto-escape, which is the same default posture, is outside the trees and is not cited.

| Behaviour | Reference |
|---|---|
| Sanitizing is an explicit call on a service, with a configured allow-list | `symfony/html-sanitizer` `HtmlSanitizer.php` `sanitize()` 7.4 `:40`, 8.1 `:39`; `sanitizeFor()` 7.4 `:45`, 8.1 `:44`; `HtmlSanitizerConfig.php` `allowSafeElements()` 7.4 and 8.1 `:152` |
| Laravel: escape by default, raw output as an explicit opt-out per echo | `illuminate/view` `Compilers/Concerns/CompilesEchos.php` `compileRegularEchos()` `:89`, `compileEscapedEchos()` `:110`, `compileRawEchos()` `:68` |
| Laravel: a value that declares itself safe HTML | `illuminate/contracts` `Support/Htmlable.php` `:5`, `toHtml()` `:12`; `illuminate/support` `HtmlString.php` `:8`, `toHtml()` `:32`; helper `e()` `Support/helpers.php:125` |

There is no Symfony attribute that marks a handler's output as trusted. The nearest Symfony piece is `HtmlSanitizer` above, which the application calls. The pieces are the same on 7.4 and 8.1 except for the shifted line numbers.

## Deliberate exceptions

- **The opt-out is a class-level attribute, not a per-value marker.** Laravel marks each value (`HtmlString`, `{!! !!}`). Here the unit that produces markup is the handler, and the adapter decides before it calls it. A handler that mixes trusted and untrusted output escapes the untrusted part itself.
- **The framework does not apply the marker.** It cannot: escaping is the host's. This has a cost. Each adapter must honour the marker, and no check in this repository confirms that it does. The check sits in each adapter's own tests (see Consumer impact).
- **No macro engine.** Hosts that want macro syntax over prose content build it in their adapter.
- **No Symfony `HtmlSanitizer` in the framework.** It is a dependency a host adapter may use to implement its default sanitizing, but the framework requires none: the allow-list belongs to the host.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| `TrustedOutput` is a final readonly marker with no arguments, targets class, function and method, and is not repeatable | tests/Shared/Attribute/TrustedOutputTest | coded |
| `TrustedOutput` is listed as `@api` | tests/Tooling/ApiStabilityListTest | coded |
| No shortcode or macro engine in `src/`: no type, function call or hook registration for shortcodes (comments and docblocks are not scanned), and no composer dependency that provides one | tests/Architecture/NoMacroEngineTest | coded |

The clauses below run in a host adapter, so their tests live in each adapter's repository and not in this table, which lists only tests of this repository. The adapter release that ships the host side carries them.

- Each adapter honours the marker: one marked and one unmarked handler give the two outcomes (the test lives in the adapter's repository). Tests: the adapter's own two-handler test.

## Consumer impact

- **middag-io/wordpress:** its shortcode layer sanitizes handler output with `wp_kses_post()` and skips it for a handler marked `#[TrustedOutput]`. Its tests register marked and unmarked handlers and assert both outcomes: `ShortcodeSupportTest::aHandlerOutputIsSanitizedWithKsesPost`, `aHandlerMarkedTrustedOutputIsNotSanitized` (a closure and a method) and `aMethodHandlerWithoutTheAttributeIsSanitized`.
- **middag-io/moodle:** the adapter offers no text-macro layer, so nothing changes. A layer added later applies the host's output cleaning by default and skips it for a marked handler, with the same two-handler test.
- **Demo:** has no handler that emits trusted markup.
- **Boilerplates:** show an unmarked handler by default. The marker appears only in a documented example where the handler escapes its own input.

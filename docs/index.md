# middag-io/framework

Moved to the hub: [framework overview](https://docs.middag.dev/framework/explanation/overview). Decision records stay in [`decisions/`](decisions/).

## Guides

| Page | Content |
|---|---|
| [Standalone application](standalone.md) | An application without a host, end to end on `StandaloneApp`: routes, login, CSRF, modules, console, queue and production settings |
| [Request lifecycle](request-lifecycle.md) | The kernel events in order and where each piece of the framework runs |
| [Data of a person](personal-data.md) | Where each module keeps data of a person, and the step that exports or erases in all of them |
| [Writing a host adapter](host-adapter.md) | The ports an adapter implements and how the conformance kit proves each one |
| [Works like Symfony](works-like-symfony.md) | The rule for Symfony names, what each area takes from Symfony unchanged, every deliberate difference, and what `FrameworkBundle` gives that this does not |
| [Coming from Laravel](coming-from-laravel.md) | The rule for Laravel names, and where each borrowed API (facades, form requests, flash, Model, Collection, route middleware) differs |
| [Running the worker](worker.md) | Messenger worker on the standalone composition, the two transport seams (declared options and a decorated factory), `WorkerFactory` for host ticks, and the host receiver contract |

## Decision records

| Record | Decision |
|---|---|
| [FW-001](decisions/FW-001-psr15-http-kernel-boundary.md) | HTTP kernel on Symfony HttpKernel with kernel.* events; PSR-15 as an optional edge |
| [FW-002](decisions/FW-002-attribute-routing-controller-auth-model.md) | Declarative routing and authorization |
| [FW-003](decisions/FW-003-schema-first-forms-form-request-escalation.md) | Validation declared as data |
| [FW-004](decisions/FW-004-form-renderer-adapters-field-type-dsl.md) | The renderer seam lives in ui; host widgets only in adapters |
| [FW-005](decisions/FW-005-multi-mode-rendering-model.md) | Multi-mode rendering, no template engine |
| [FW-006](decisions/FW-006-inertia-spa-bridge.md) | Inertia server side inside the framework |
| [FW-007](decisions/FW-007-signal-hook-reactive-model.md) | Events on symfony/event-dispatcher, hooks with WordPress grammar, and a host event bridge |
| [FW-008](decisions/FW-008-command-bus-async-job-model.md) | Messenger and scheduler: one bus, the Symfony worker, routing by attribute, recurring commands |
| [FW-009](decisions/FW-009-shortcode-processing.md) | Output sanitized by default; opt out with #[TrustedOutput] |
| [FW-010](decisions/FW-010-typed-exception-hierarchy.md) | One framework exception family that is an HTTP exception, with Symfony owning status and log |
| [FW-011](decisions/FW-011-framework-composer-portability.md) | Why a separate FRAMEWORK package exists |
| [FW-012](decisions/FW-012-kernel-boot-lifecycle.md) | Compiled container as the only resolver, frozen before modules boot |
| [FW-013](decisions/FW-013-repository-persistence-boundary.md) | Model: own persistence layer with Laravel Model semantics |
| [FW-014](decisions/FW-014-segregated-controller-role-interfaces.md) | Segregated controller role interfaces |
| [FW-015](decisions/FW-015-hosts-are-adapters-of-framework-ports.md) | Hosts are ADAPTERS of framework ports |
| [FW-016](decisions/FW-016-statics-as-a-bounded-exception.md) | Static state as a bounded exception |
| [FW-017](decisions/FW-017-database-abstraction.md) | Database abstraction |
| [FW-018](decisions/FW-018-capability-requirement-declaration-scope.md) | Capability requirement declaration scope |
| [FW-019](decisions/FW-019-argument-resolution-and-input.md) | Argument resolution and request input on the Symfony ArgumentResolver |
| [FW-020](decisions/FW-020-access-and-security-invariant.md) | Access and security invariant |
| [FW-021](decisions/FW-021-session-flash-and-csrf.md) | Session, flash and CSRF on Symfony HttpFoundation and security-csrf |
| [FW-022](decisions/FW-022-container-discovery-and-facades.md) | Container, service discovery and facades on Symfony DependencyInjection |
| [FW-023](decisions/FW-023-infrastructure-services-on-symfony-contracts.md) | Infrastructure services over Symfony contracts: hasher, mail, HTTP client, cache, translation, HMAC |
| [FW-024](decisions/FW-024-ports-stability-and-conformance-kit.md) | Ports, stability levels and the conformance kit |
| [FW-025](decisions/FW-025-standalone-default-composition.md) | Standalone default composition: one final class, closed options, fixed listener order |
| [FW-026](decisions/FW-026-entry-rule-until-2-0-0.md) | The entry rule of 2.0.0: what may still enter before the cut |
| [FW-027](decisions/FW-027-personal-data-places.md) | Personal data: each module declares its places, and one step exports or erases in all of them |

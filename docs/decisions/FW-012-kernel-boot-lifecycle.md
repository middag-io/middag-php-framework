---
title: 'Compiled container as the only resolver, frozen before modules boot'
status: accepted
date: 2026-03-29
last-updated: 2026-12-28
lang: en
domains: [framework, kernel]
deciders: [leadership]
decision: 'A compiled Symfony container is the only resolver, built from discovery, framework defaults and module extensions, optionally dumped to a cache, and frozen before modules boot; module failure handling is a pluggable policy.'
related: [FW-001, FW-007, FW-008, FW-011, FW-013, FW-016, FW-022, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/kernel-boot-lifecycle.md]
---

# FW-012: Compiled container as the only resolver, frozen before modules boot

## Context

A set of modules has to become a running process in one reliable sequence. Dependencies are resolved by the container, not wired by hand. No module may change bindings after other code depends on them. A broken module must not take the whole host down unless the consumer wants it to.

## Decision

The boot sequence has two phases, split by the compile.

**Before the compile** (the only time bindings change):

1. Synthetic definitions for what the host hands in (the container itself and host objects).
2. `FrameworkDefaults::register()`, then `ServiceDiscovery` over the component's resource, then the component's `config/services.php` when it exists (FW-022).
3. For each module, in dependency order: its container extension is registered and loaded, and its `build()` adds compiler passes (FW-022, "Component composition").
4. `KernelPasses::register()` adds the framework's compiler passes and, through the event dispatcher registrar (FW-007), the dispatcher.

**The compile.** The container is compiled at most once per boot; a boot that loads the dumped class does not compile. Circular dependencies fail the compile and are never worked around with proxies. With a cache directory, the compiled container is dumped with `PhpDumper` and later boots load the dumped class (FW-022, "Compiled and dumped container"). With a version, in the `$version` of `ContainerFactory` or in the `version` option of `StandaloneApp`, each version of the application has a file of its own, so an update never starts from the container of the version before (amendment of 2026-12-28).

Amendment of 2026-12-28. The compile tells every configuration error at once. `KernelPasses::register()` puts two passes in the place of Symfony's checks of the missing references and of the services that cannot be built (`MissingReferencesPass`, `DefinitionErrorsPass`), which stop at the first error; the access check and the guarantees of the standalone composition join the same list. One error keeps the exception it always had. Two or more are thrown in one `InvalidArgumentException` that lists them. A pass that stops the compile for another reason still stops it there.

**After the compile** (the container is frozen):

1. The synthetic services are set.
2. Each facade slot bound to this kernel receives the container.
3. Each module's `register()` and `boot()` run. A module can resolve services while it boots but cannot add bindings.
4. What happens when a module fails to boot is decided by a policy the consumer supplies.

Amendment of 2026-12-28: whose module failed.

- The policy also receives the failures of `register()`. `ContainerFactory::registerModules()` runs that step and answers the modules to boot. Before, `register()` ran outside the policy, and a failure there always stopped the start.
- A module that the policy isolated is not booted, and neither is a module that depends on it. The log names the two.
- `BootIsolateFailurePolicy` says whose the module is, in its one `critical` line. By default a module of the application stops the start, so its defect is seen at the publication, and one that a third party wrote is isolated. Before, it isolated every module.
- The code that loads the modules knows whose each one is, by where it found it, and gives the list of the third parties when it builds the policy (`thirdParty`). Neither `ModuleInterface` nor `BootFailurePolicyInterface` changes: a module does not say whose it is.
- The product still chooses. `isolateOurs: true` isolates every module, and a policy of its own decides as it likes. With no policy, every failure stops the start.

A facade swap (FW-022) is runtime state held by a registry service, not a binding. It does not change any definition, and it holds the same way on the compiled and on the dumped container. It lives until the swap is cleared or the container is discarded. `Container::reset()` also drops it, so whoever calls `Container::reset()` calls `clearResolvedInstances()` on each slot bound to that container, and `ContainerFactory::reset()` clears and unbinds every slot it bound. A shared service first built while the swap is active keeps the swapped instance for the life of the container. The facade slot map that points at the container is static state from the closed list of FW-016.

The module contract is minimal: governed module vocabulary, such as dependency cascades and distribution classes, lives in the components.

## Symfony/Laravel reference

| Behaviour | Reference (7.4: `symfony/dependency-injection` and `symfony/http-kernel` v7.4.25; 8.1: v8.1.13) |
|---|---|
| A compiled builder refuses new non-synthetic services | DI `ContainerBuilder.php` `set()` 7.4 `:538-548`; 8.1 `:536-546` |
| Extensions registered, then bundle `build()`, then compile | 7.4 HttpKernel `Kernel.php` `:662-663`, `:672`, `:682`; 8.1 DI `Kernel/KernelTrait.php` `:318-319`, `:330`, `:341` |
| Dump into a config cache | 7.4 HttpKernel `Kernel.php` `:420-426`, `:709`; 8.1 DI `Kernel/KernelTrait.php` `:120`, `:359`, `:470`; DI `Dumper/PhpDumper.php` `dump()` 7.4 `:131`, 8.1 `:133` |
| Cycles rejected at compile | DI `Compiler/PassConfig.php` (`CheckCircularReferencesPass`, optimization passes) 7.4 `:78`, 8.1 `:79` |

## Deliberate exceptions

- **The kernel is not Symfony's `Kernel`.** Hosts own the request entry and the process (a Moodle page, a WordPress hook), so the framework keeps its own `ContainerFactory` and boot sequence. Each step uses the Symfony piece that does the same job: extensions, compiler passes, `PhpDumper` and `ConfigCache`.
- **Module boot failures go to a policy.** Symfony has no notion of a failed bundle. A host that runs third-party modules needs to choose between aborting and isolating.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| No binding after compile | `tests/Kernel/ContainerFactoryLifecycleTest` (`addSyntheticAfterBuildThrowsLifecycleViolation`) | coded |
| Module boot failures routed to the policy | `tests/Kernel/ContainerFactoryLifecycleTest` (`bootModulesBootsEachAndRoutesFailuresToThePolicy`), `tests/Kernel/Bootstrap/BootRethrowFailurePolicyTest`, `tests/Kernel/Bootstrap/BootIsolateFailurePolicyTest` | coded |
| A module of the application stops the start and one of a third party is isolated, in `register()` and in `boot()`; a module that depends on the isolated one is not booted; a product may isolate its own too (amendment of 2026-12-28) | `tests/Kernel/Bootstrap/BootIsolateFailurePolicyTest`, `tests/Kernel/ContainerFactoryLifecycleTest` (`registerModulesAnswersTheModulesThatRegisteredAndRoutesFailuresToThePolicy`), `tests/Runtime/StandaloneModuleOwnershipTest` (`aModuleOfTheApplicationThatFailsStopsTheStartInBothSteps`, `aThirdPartyModuleThatFailsIsIsolatedWithTheOnesThatNeedItAndTheRestAnswers`) | coded |
| Every missing piece is told at once, with who needs it; a single one keeps Symfony's exception (amendment of 2026-12-28) | `tests/Kernel/StartErrorsTest` (`everyMissingPieceOfTheCompileIsToldInOneErrorWithWhoNeedsIt`, `oneMissingPieceKeepsTheExceptionOfSymfony`) | coded |
| Cycles rejected at compile | Symfony container compilation | coded |
| Discovery, defaults and module extensions before the compile, in that order | `tests/Kernel/ServiceDiscoveryTest` (`aHostDefinitionReplacesTheDiscoveredOne`, `asAliasPicksAnImplementationAndReplacesAFrameworkDefault`), `tests/Kernel/Module/ModuleCompositionTest` (`theModuleExtensionLoadsWithoutConfigAndItsPassRuns`) | coded |
| Dumped container used on later boots, same services as in memory | `tests/Kernel/CachedContainerParityTest` | coded |

## Consumer impact

- **middag-io/moodle and middag-io/wordpress:** a host that builds its own `ContainerBuilder` follows the same order, calls `KernelPasses::register()`, which also registers the event dispatcher, and never sets a non-synthetic service after the compile. A host with a writable cache directory (Moodle's `localcachedir`, WordPress uploads or a configured path) passes it to the factory to get the dumped container.
- **Demo and boilerplates:** modules add services through their extension and `build()`, never after the compile. Tests that need another implementation of an injected dependency replace the definition before the compile, or swap the facade accessor before the consumer is built.

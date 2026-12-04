---
title: 'Why a separate FRAMEWORK package exists'
status: accepted
date: 2026-04-11
last-updated: 2026-12-04
lang: en
domains: [framework, portability]
deciders: [leadership]
decision: 'The framework is a separate OSS package with no host and no proprietary code; dependencies only point down.'
related: [FW-007, FW-012, FW-015, FW-023, middag-php-ui:UI-001]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/explanation/architecture.md]
---

# FW-011: Why a separate FRAMEWORK package exists

## Context

The generic plumbing (kernel, container, HTTP, forms, bus, persistence) started as a folder inside one Moodle product plugin. MIDDAG builds products for more than one host, and the plumbing has nothing product-specific in it. The question is where that plumbing lives and what it is allowed to depend on.

| Design | Why not |
|---|---|
| A `classes/framework/` folder inside the Moodle product plugin | Other hosts and third parties cannot use it. |
| One proprietary package holding both the plumbing and the governed domain | Third parties cannot build on it, and the boundary stays a matter of review. |
| Packages that mix OSS and proprietary code, switched by feature flags | The boundary cannot be checked mechanically. |
| A separate OSS Composer package with no host code and no proprietary code, where dependencies only point down: ui, then framework, then host adapters, proprietary packages and tooling | Chosen. |

Two further facts shape the rules:

- **Hosts ship shared copies of libraries.** Moodle bundles its own Symfony and PSR packages. A requirement wider than the code needs rules a host out.
- **Copies of the framework can meet in one PHP process.** A product plugin's scoper prefixes third-party packages only, because the `Middag\*` libraries are a public API. The framework itself is therefore not prefixed. When two plugins in one process each bundle `middag-io/framework`, both copies declare the same `Middag\Framework\*` classes. Each class comes from the copy whose autoloader served it first. Composer registers its autoloader with prepend, so the copy registered last is asked first for a class that is not loaded yet, and a class that is already loaded stays with the copy that served it. The process therefore mixes the two copies class by class, whatever version the other plugin tested against.

## Decision

- The framework is its own OSS Composer package, versioned on its own. It contains no host code and no proprietary code.
- Its only MIDDAG dependency is ui. Every other MIDDAG package may depend on the framework, and the framework never depends on any of them. Governed concerns live in downstream proprietary packages.
- Host identity and configuration come from outside the package (FW-015).
- The boundary is a hard gate with zero allowed violations and no allowlist. Two checks run in CI as `composer check:portability`:
  - deptrac, with a `Host` layer that no layer may depend on, and `--fail-on-uncovered` so that any dependency outside the allowed layers fails;
  - `bin/portability-scan.php`, which finds host globals, host functions, absolute paths and `require`/`include` in `src/`.
- **Constraint floors.** A constraint states the lowest version the code works on, never the newest available. A floor raised for no reason rules out a host that ships an older shared copy. `symfony/deprecation-contracts` is the standing example of a floor to lower: nothing in `src/` calls `trigger_deprecation()`, and every Symfony package in the graph accepts `^2.5|^3`, while the framework's `composer.json` requires `^3.5`. The floor the code works on is `^2.5|^3`.
- **Prefixing third-party packages is a product decision, not a framework one.** The Moodle plugin prefixes a closed list of third-party packages. Using the host's copies instead is not viable: the proprietary libs need `firebase/php-jwt ^7` (a security release) while every supported Moodle ships 6.10 or 6.11; Monolog, `google/auth` and `symfony/string` are absent from the older Moodle versions; and the official 5.2 and 5.3 ZIPs ship without `vendor/`. The closed-list prefixing stands until the minimum supported Moodle is 5.3 or newer and Moodle ships `firebase/php-jwt` 7.x. The framework's part is to keep its constraints at their real floor.
- **Unprefixed copies at different versions in one process (a separate risk).** The framework does not try to detect or load a second copy. When two products each bundle an unprefixed `middag-io/framework`, a product can run on classes of a version it did not test, and a class can come from a different copy than its neighbours. A version read from `Composer\InstalledVersions::getVersion('middag-io/framework')` answers for the copy whose autoloader was registered last, which is not always the copy that serves a given class. The version of a running class is the one in the vendor directory of the file `ReflectionClass::getFileName()` reports for it. How a product protects itself against the mix is the product's decision.
- **Shared statics are part of this risk.** Two products that share one framework copy share its process-level state. FW-016 lists that state and how each entry is scoped.

## Symfony/Laravel reference

Packages: `symfony/*` 7.4 is v7.4.25 (`messenger`, `doctrine-messenger` v7.4.24), 8.1 is v8.1.13 (`messenger`, `doctrine-messenger` v8.1.12). `vendor/composer/*` is generated by Composer 2.11.3 and is identical in the two trees. Laravel has no counterpart: its packages are one monorepo split.

| Behaviour | Reference |
|---|---|
| Constraint floor: every Symfony package accepts `^2.5\|^3` | `http-kernel/composer.json` 7.4 `:20`, 8.1 `:21`; `dependency-injection/composer.json` 7.4 and 8.1 `:21`; `http-foundation/composer.json` 7.4 and 8.1 `:20`; `serializer/composer.json` 7.4 and 8.1 `:20`; `messenger/composer.json` 7.4 and 8.1 `:22` |
| Dependencies point down: a bridge requires the core component, the core component requires no bridge | `doctrine-messenger/composer.json` 7.4 `:21` (`symfony/messenger ^7.2\|^8.0`), 8.1 `:23` (`^8.1`); `messenger/composer.json` names no `doctrine` package in either tree |
| Composer registers its autoloader with prepend, so the last registered copy is asked first for a class | `autoload_real.php` 7.4 and 8.1 `:32` (`$loader->register(true)`); `ClassLoader.php` `register()` `:387-389` (`spl_autoload_register(..., $prepend)`), `:395-396` (a prepended loader goes first in `$registeredLoaders`), `loadClass()` `:423` |
| The first installed-versions file that knows a package answers for it, in the order of `$registeredLoaders`, so the last registered copy answers | Composer `InstalledVersions.php` `getVersion()` `:179`, `getInstalled()` `:347`, loop over `ClassLoader::getRegisteredLoaders()` `:358`; `ClassLoader::getRegisteredLoaders()` `:482` |

Difference between 7.4 and 8.1: the floor is the same (`^2.5|^3`). Symfony 8.x needs PHP 8.4.1 (`http-kernel/composer.json` 7.4 `:19` is `>=8.2`, 8.1 `:19` is `>=8.4.1`) and the framework's `php` constraint is `^8.3`, so a host on PHP 8.3 resolves to Symfony 7.4.

## Deliberate exceptions

- **The boundary has no allowlist.** Symfony's own packages allow some exceptions. Here a single `Host` match fails the build, because an allowlist would make the guarantee unreviewable.
- **Seams that only a downstream package fills look incomplete to an OSS user.** A port with no framework implementation is the example. These seams stay, because the framework cannot name the downstream package that fills them.
- **Cross-package changes need coordinated releases.** A change that spans packages is released in each repository, and an adapter may pin a different framework minor. This is the cost of the split.
- **No runtime detection of a second copy.** A guard in the framework would live in a copy that may not be the one serving the other classes, so the protection sits with the product.
- **Third-party packages stay prefixed in the Moodle plugin** for the reasons in the Decision, until both conditions there hold.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| No host namespace or host global in `src/` | deptrac `Host` layer and `bin/portability-scan.php`, run by `composer check:portability` | coded |
| No proprietary or unknown dependency | deptrac `--fail-on-uncovered` in `composer check:portability` | coded |
| No host adapter directory in `src/` | tests/Architecture/NoHostAdapterDirectoryTest | coded |
| Zero violations, no allowlist | `composer check:portability` in CI (`composer check`) | coded |
| `@api` is exactly what `API-STABILITY.md` lists, so the surface a product relies on is the one the framework promises | tests/Tooling/ApiStabilityListTest | coded |
| Constraints sit at the real floor: `symfony/deprecation-contracts` accepts `^2.5` while `src/` never calls `trigger_deprecation()` | tests/Tooling/ComposerConstraintFloorTest | planned |

## Consumer impact

- **middag-io/moodle:** the kernel is one per process and products enter it as modules of the same container, so one framework copy serves them all. The adapter keeps the closed-list prefixing of third-party packages and excludes `Middag\*` from the scoper.
- **middag-io/wordpress:** each plugin may bundle its own copy, so this is where two copies of different versions meet. The mix of copies described in the Decision is a risk of the adapter's products, and each product decides how to guard against it.
- **Demo:** a single product per process, so one framework copy serves it.
- **Boilerplates:** scope only third-party packages and never `Middag\*`.

# Contributing

Thanks for your interest in `middag-io/framework`. This guide covers the
workflow, coding standards, and quality pipeline the project expects.

## Workflow

1. Fork and clone.
2. Create a feature branch off `main`.
3. Run the full check suite locally before pushing: `composer check && composer test`.
4. Open a pull request against `main`.

## Coding standards

### Typing and formatting

- `declare(strict_types=1);` at the top of **every** PHP file, no exceptions.
- The style is **PSR-12 plus the `@PhpCsFixer` ruleset**, enforced by
  PHP-CS-Fixer (`.php-cs-fixer.dist.php`). `camelCase` for methods and
  properties, `PascalCase` for classes.
- **PSR-4**: the namespace mirrors the path — `Middag\Framework\<Concern>\...`.
- Explicit types on every signature (parameters and return). Target PHP `^8.3`;
  use enums, `readonly`, and `final` where they fit.
- Symbols are imported with `use` (the fixer's `global_namespace_import` is on);
  avoid inline FQCN when a `use` already exists.
- The Apache-2.0 license header is applied automatically by PHP-CS-Fixer — run
  `composer fix` and it is added for you.

### Naming by type tier

Each concern owns typed sub-namespaces. Put each symbol where it belongs (see
[Architecture](#architecture)):

| Symbol      | Directory             | Convention                                          |
| ----------- | --------------------- | --------------------------------------------------- |
| Interface   | `<Concern>/Contract/` | mandatory `*Interface` suffix, no implementation    |
| Enum        | `<Concern>/Enum/`     | backed (`: string` / `: int`), immutable            |
| Attribute   | `<Concern>/Attribute/`| `#[Attribute]` class                                |
| DTO / data  | concern root or `Dto/`| dumb data: no business rules, no I/O                |

An interface always ends in `*Interface` and never sits at the concern root.

### Docblocks and the public surface

- `@api` marks the stable public surface: what consumers may call and what the
  generated reference documents. It follows semver.
- `@internal` marks implementation detail that may change without notice.
- A docblock explains the **why** and the non-obvious contracts (immutability,
  ON/OFF modes, behavioural divergences). Do not restate what a typed signature
  already says.
- ASCII diagrams in docblocks are welcome for non-trivial pipelines or state
  machines.

### Tests

- Cover **new behaviour** with a test. The project does not require 100%
  coverage, but every public, testable seam has a test.
- `tests/Unit` is pure (no I/O); `tests/Integration` is DB-aware where
  applicable.
- Documented footguns (for example, the immutable query builder) **must** have a
  test that proves the behaviour.
- `tests/Cases` runs the cases of `middag-io/test-cases` with `composer
  test:cases`. A fix that makes a known case pass takes it out of `known()` in
  the same change. See [`tests/Cases/README.md`](tests/Cases/README.md).

## Quality gates

Everything green before you push:

```bash
composer check    # PHPStan (level 8) + PHP-CS-Fixer + Rector, all dry-run
composer test     # PHPUnit
composer test:cases # the cases of middag-io/test-cases
composer fix      # auto-fix: PHP-CS-Fixer + Rector
composer fix:all  # style → rector → style (re-settles formatting after Rector)
```

- PHPStan runs at **level 8** with zero new errors, on the floor
  (`.phpstan.neon`, PHP 8.3) and on the ceiling (`.phpstan-ceiling.neon`,
  PHP 8.6, run by `composer check:stan:ceiling` on the `check (PHP 8.6,
  ceiling)` job). The baseline (`phpstan-baseline.neon`) is **empty**: an
  error is fixed, not baselined. An entry that cannot be fixed carries a
  comment saying why, grouped with the others of its kind. Use
  `@phpstan-ignore-line` only with a comment that justifies it. Level `max`
  stays the target after 2.0.0.
- PHP-CS-Fixer and Rector must be clean (the dry-run shows no diff).
- CI measures line coverage once, on the floor, against the
  `coverage-floor` of [`.github/workflows/ci.yml`](.github/workflows/ci.yml).
  It is a ratchet: raise it when the real figure rises, never lower it to
  make a red run green.
- The floor is **aggregate line coverage**: how much of `src/` runs under the
  whole suite. `covers` attributes are **not** used to narrow it, because they
  throw away every line a test runs outside its declared target, and the
  `php_unit_test_class_requires_covers` rule of PHP-CS-Fixer is off for that
  reason. Write `#[CoversNothing]` by hand only where it is true — a test that
  reflects over an interface, say — and say why in a comment. The instrument
  for "is this really tested" is mutation testing, not a covers list.

## Commit messages and branch

[Conventional Commits](https://www.conventionalcommits.org/):

```
type(scope): short summary

Longer body when the "why" isn't obvious.
```

- Types: `feat`, `fix`, `refactor`, `perf`, `docs`, `style`, `test`, `build`,
  `ci`, `chore`, `revert` — the set `release-please` maps to CHANGELOG sections.
- One scope per commit, lowercase — the `commit-msg` hook rejects
  comma-separated multi-scope subjects.
- Do **not** mark a breaking change with `!` or a `BREAKING CHANGE:` footer
  outside a MAJOR release: the hook accepts both, but the version check
  can refuse them (see [Versioning](#versioning-release-please)).
- **Never** add `Co-Authored-By` trailers.
- The branch base is **`main`**.

### Versioning (release-please)

Releases are cut **exclusively** by `release-please` — never by a manual tag.
It reads the commit history to compute the next version and the CHANGELOG.

- The MIDDAG PHP libraries share only the MAJOR version; the MINOR is per
  library. The maintainers open and close each repository's `2.N` release
  window, and a `feat:` commit needs that window open (or a MAJOR window). The
  `1.x` line is pre-stable and unsupported.
- Until `2.0.0` a break ships as `feat:` (never `fix:`, `refactor:` or
  `chore:`), never with `!` or a `BREAKING CHANGE:` footer.
- Every PR runs `php-version-family-check / check` against the repository
  variable `PHP_LIBS_OPEN_RELEASE`, which is opened only in the repository
  being cut. A PR that waits on it is kept current by merging `main`, never
  by rebase or force-push.

The public surface and the versioning rules live in
[`API-STABILITY.md`](API-STABILITY.md); the family support rules live on
[Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility).

## Pull request checklist

1. `declare(strict_types=1);` in every new file.
2. Interfaces in `<Concern>/Contract/` with the `*Interface` suffix; enums in
   `Enum/`; attributes in `Attribute/`.
3. `@api` / `@internal` marked on the surface you touched.
4. New behaviour covered by a test; documented footguns covered by a test.
5. `composer check && composer test` green.
6. Boundaries respected (see [Architecture](#architecture)): no host APIs, no
   proprietary `core` imports, the UI layer stays agnostic.
7. Conventional Commit, no `Co-Authored-By`, single scope.

## Architecture

The framework is platform-agnostic: host-specific code lives in adapters
(`middag-io/moodle`, `middag-io/wordpress`) or in standalone consumers, never in
the framework itself.

The source tree is **concern-first**: each concern (`Bus/`, `Database/`,
`Persistence/`, `Http/`, `Kernel/`, `Form/`, `Logging/`, …) is a top-level
directory that owns its own `Contract/`. There is no single top-level
`Contract/` or `Infrastructure/` layer. Every port either has an OSS default
in-tree (`EnvConfigResolver`, `PdoConnectionAdapter`, `NullUserContextResolver`,
`InertiaRenderer`) or is needed only by a host that provides it; the ports
without a default are listed in
[`API-STABILITY.md`](API-STABILITY.md#ports-without-an-open-source-implementation).

The full technical reference — the concern map, the 3-tier layout rule, the
bridge contracts, the Active-Record / Eloquent compatibility matrix, and the
known OSS boundaries — lives on [docs.middag.dev](https://docs.middag.dev/framework/explanation/architecture).
This repository keeps no second copy of it.

## Code of conduct

This project follows the [`CODE_OF_CONDUCT.md`](https://github.com/middag-io/middag-php-framework/blob/main/CODE_OF_CONDUCT.md). By
participating you agree to uphold it.

## Security

Found a security issue? Follow [`SECURITY.md`](https://github.com/middag-io/middag-php-framework/blob/main/SECURITY.md). Please do not open a
public issue for vulnerabilities.

## License

By contributing you agree your contribution is released under the Apache License
2.0, the same license as the project.

# Security Policy

## Supported versions

From `2.0.0`, the first supported release, `middag-io/framework` is part of the `middag-php-*` version family ([Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility)). Security fixes go to the latest MINOR of the current MAJOR. When the next MAJOR ships, the last MINOR of the previous MAJOR receives critical and high severity security fixes for 6 months, or until the end of life of the PHP or host version that motivated the new MAJOR, whichever comes first.

## Threat model

The code of a plugin or an application built on the framework, its compiler passes included, is trusted: it runs in the same PHP process as the framework. The boot and post-compile checks of the access wiring protect against configuration errors, not against a hostile component. The security boundary is untrusted input: the request, the values bound into SQL, the URLs and headers of outgoing HTTP calls, and queue payloads. A report that needs the attacker to control the component's own code or configuration is not a vulnerability of the framework; a way for untrusted input to get past a defence is. The full model is in [FW-020](docs/decisions/FW-020-access-and-security-invariant.md#threat-model).

## Dependency policy

- Each runtime dependency in `composer.json` is a deliberate addition; optional integrations stay in `suggest`.
- Every constraint is a version range the CI proves at its lowest and its highest resolution; the repository keeps no `composer.lock`, and none is shipped to consumers.
- `composer audit` runs on every pull request, on every push to `main` and on the weekly scheduled run: the `composer audit` job resolves a lock without installing anything and fails on any advisory against that resolved set, and each check job fails on a critical or high advisory against the versions it resolved. A failing audit blocks a release until the constraint excludes the affected versions.
- A security fix in a dependency is adopted by raising the floor of its constraint in the next MINOR of the supported line, following the dependency floor rule of [`API-STABILITY.md`](API-STABILITY.md).
- Abandoned packages are reported by the audit and replaced before the next MINOR.

## Reporting a vulnerability

Do not open public issues, pull requests or discussions for security problems.

Report privately through either:

- GitHub private vulnerability reporting: **Report a vulnerability** under the repository's **Security** tab, or
- email to **security@middag.io**.

Include a description and its impact, steps to reproduce or a proof of concept, and the affected versions.

## What to expect

- **Acknowledgement** within 5 business days.
- **Triage:** we confirm whether the report is accepted and share our plan for a fix. There is no fixed deadline for the fix.
- **Coordinated disclosure:** please keep the report confidential until a fix is released.
- **Credit:** we credit reporters who want it once the issue is resolved.

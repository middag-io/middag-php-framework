# Decision records

Each `FW-NNN-*.md` file records one architecture decision of `middag-io/framework`. The list with a one-line summary of each record is in [`../index.md`](../index.md#decision-records).

## Front matter

| Key | Meaning |
|---|---|
| `title` | The decision in one line |
| `status` | `accepted` for a decision in force |
| `date`, `last-updated` | When the record was accepted and when it last changed (ISO 8601) |
| `decision` | A one-sentence summary |
| `related` | Other records it depends on or constrains; `<repo>:<id>` names a record of another `middag-php-*` repository |
| `enforced_by` | Static checks and documentation pages that enforce or mirror it |

## Sections

A record states the context, the decision, the consequences for each consumer (Moodle adapter, WordPress adapter, demo, boilerplates), the deliberate exceptions to the Symfony or Laravel behaviour it follows, and the tests that prove it.

## The "Tests that prove it" table

Every clause of a decision that code must keep has a row with three columns: the clause, the test or check that proves it, and its state.

| State | Meaning |
|---|---|
| `coded` | The clause is in the code and the cited test exists and runs in CI. The cell names the test class under `tests/` and, in parentheses, the test methods |
| `n/a` | The row describes a step that has no behaviour of its own to test (for example, a position in an ordered list proven by the rows around it) |

A clause whose code has not been written yet is not listed: it stays in the decision text until a pull request adds both the code and the test. A row never points to a test that does not exist.

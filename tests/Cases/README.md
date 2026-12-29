# The cases of middag-io/test-cases

[`middag-io/test-cases`](https://github.com/middag-io/tests-middag-cases) says in
JSON what a library has to do, with no code: one file for each set, and in each
case the steps and what is expected of them. This folder runs them against this
library.

```bash
composer test:cases                          # every set
composer test:cases -- --testsuite queue     # one set
composer test:cases:break -- queue           # breaks the library on purpose, and says which cases notice
```

They have a configuration of their own, `tests/Cases/phpunit.xml`, and are not in
`composer test`: some sets replace the clock and the random numbers of PHP inside
a namespace of Symfony, and that holds for the whole process.

## What is in a folder

| File | What it is |
|---|---|
| `<Set>/<Set>CasesTest.php` | The test of the set, and the lists of what does not pass and of what does not run here. |
| `<Set>/<Set>Adapter.php` | Turns each step into calls of the public interface, and answers with what the library did. |
| `<Set>/App` | The application that the set starts, when it needs one. |
| `<Set>/breaks.php` | The changes of `composer test:cases:break`, each with its name. It is not in the CI. |

`known()` holds each case that does not pass, with the reason: it fails, the
library does not have it, or it does not apply here. A case of that list that
starts to pass makes the test fail, so take it out of the list in the same
change. `elsewhere()` holds what only a browser or a host answers, and it does
not run.

## In a library that builds on this one

The archive of a release has no `tests/`. Ask for the source, and load the folder
in the development of your library:

```json
{
  "require-dev": { "middag-io/test-cases": "^0.1" },
  "config": { "preferred-install": { "middag-io/framework": "source" } },
  "autoload-dev": {
    "psr-4": { "Middag\\Framework\\Tests\\Cases\\": "vendor/middag-io/framework/tests/Cases/" }
  }
}
```

Then a test of yours extends `CaseTestCase` and uses the adapter of a set, or one
of its own. Load `vendor/middag-io/framework/tests/Cases/bootstrap.php` before the
first test. A set that uses an optional package (`doctrine/dbal`,
`symfony/doctrine-messenger`, `symfony/lock`, `sentry/sentry`) needs it in your
`require-dev` too, in the version that this library names. These classes are not public API, and a release may change them.

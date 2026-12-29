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
a namespace of Symfony, and that holds for the whole process. The extensions `pcntl`
and `posix` are needed too, because a case ends the process in the middle of a write.

## What is in a folder

| File | What it is |
|---|---|
| `<Set>/<Set>CasesTest.php` | The test of the set, and the lists of what does not pass and of what does not run here. |
| `<Set>/<Set>Adapter.php` | Turns each step into calls of the public interface, and answers with what the library did. |
| `<Set>/App` | The application that the set starts, when it needs one. |
| `<Set>/breaks.php` | The changes of `composer test:cases:break`, each with its name. It is not in the CI. |

The library has to be the one that answers. A program that writes the answer by
itself, counts in the place of the library or gives a value another name proves
nothing, so each rule has a break in `breaks.php`: with the rule gone from `src/`,
a case has to fail. `'by'` names the cases that have to notice, for a case that
another one could hide.

In `f05` the adapter does more than turn a step into a call. It
turns on `compareAfterWrite`, which is off by default in `LocalFilesystem`. And it gives
`contents_changed` the name `digest_mismatch`, because the cases have one word for what is
not what was announced and for what changed on the way. It is the library that refuses.

## What does not pass

`known()` holds each case that does not pass, with the reason and with where:

- **Outcome.** `Fails`: the library does it in another way, by decision or not.
  `Missing`: the library does not have it. `NotHere`: the application, the browser
  or a host answers it.
- **`differs`.** The step and the fields that are not as the case says. Everything
  else of the case is checked. When one of these fields starts to be right, or
  another one stops being, the test fails: correct the list in the same change.
- **`notRun`.** The steps that nobody runs. Nothing tells when they start to pass,
  so the reason says it, and says who answers them.

An entry that depends on a version of PHP, of Symfony or on the database is there
only with it, and the reason says which one.

`elsewhere()` holds the steps that only a browser or a host answers, in a case
where the others pass, or the whole case.

`EverySetIsReadTest` compares both lists with the package, so a case, a step or a
field that is not there fails. A skipped test fails too.

## The database

The sets run on SQLite. `DATABASE_SERVER` names a server, and each case makes a
database of its own there. The CI runs the sets that write on MySQL and on
PostgreSQL:

```bash
DATABASE_SERVER=mysql://root:secret@127.0.0.1:3306 composer test:cases -- --testsuite database,queue
```

## In a library that builds on this one

The archive of a release has no `tests/`. Load the folder in the development of
your library:

```json
{
  "require-dev": { "middag-io/test-cases": "0.1.0" },
  "autoload-dev": {
    "psr-4": { "Middag\\Framework\\Tests\\Cases\\": "vendor/middag-io/framework/tests/Cases/" }
  }
}
```

Then, after each install, ask for the source of this library alone:

```bash
composer reinstall middag-io/framework --prefer-source
```

`preferred-install` in `composer.json` is not enough: `--prefer-dist` in the command
line, which a CI often has, wins over it.

The version of `middag-io/test-cases` is one, and not a range, so every job of the
CI runs the same cases. Take the one that this library names.

Then a test of yours extends `CaseTestCase` and uses the adapter of a set, or one
of its own.

Give the cases a PHPUnit configuration of their own, with
`vendor/middag-io/framework/tests/Cases/bootstrap.php` as its bootstrap. That file
replaces functions of PHP, such as the clock, for the whole process, and the other
tests of your library must not run with them.

A set that uses an optional package (`doctrine/dbal`, `symfony/doctrine-messenger`,
`symfony/lock`, `symfony/filesystem`, `sentry/sentry`) needs it in your `require-dev`
too, in the version that this library names. The sets that stop a process need
`ext-pcntl` and `ext-posix`.

Two places say what your library starts, and your bootstrap sets them:

- `Applications::$host` makes the application in the process of the test.
- `Applications::$processes` names a file for each set that starts a process of its
  own, which `$host` does not reach: `access`, `console` and `start`. Your file takes
  the same arguments and the same variables as the `server.php` or the `console.php`
  that it replaces.

```php
Applications::$processes['console'] = __DIR__ . '/console.php';
```

These classes are not public API, and a release may change them.

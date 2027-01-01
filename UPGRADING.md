# Upgrading

Stable support applies from `2.0.0`, the first supported release of
`middag-io/framework`. Each section below covers an upgrade between two
supported releases.

## Between release candidates of 2.0.0

A release candidate has no support promise. This section says what a project
that already runs one has to look at.

### To 2.0.0-rc.53

- **The pattern of a `matches` condition is read as a field `pattern` is,** with the `v` flag of ECMAScript, and the screen reads it so too. It still looks anywhere in the value. Update `middag-io/moodle` and `@middag-io/react` together with this version: before, each side may give another answer.
  - **A character is one code point,** so `^.$` holds for an emoji. `\p{L}` and `\u{1F44D}` are read now, and were refused.
  - **Some patterns that were read are refused when the field is built,** with the reason, because a browser refuses them or the server cannot read them alike. Write them in another way:

    | Before | Now |
    | --- | --- |
    | `a\-b` | `a-b` |
    | `[a-]`, `[-a]` | `[a\-]` |
    | `[(]`, `[/]`, `[[]` | `[\(]`, `[\/]`, `[\[]` |
    | `a{`, `}`, `]` | `a\{`, `\}`, `\]` |
    | `[!!]`, `[~~]`, and the same with ``# $ % * + , . : ; < = > ? @ ^ ` `` | `[!]`, `[~]`: each sign once |
    | `(?=a)*b`, `(?=a)?b` | `b`: a lookahead that may be absent asks for nothing |
    | `(?=a)+b`, `(?=a){2}b` | `(?=a)b` |
    | `[\1]` | `[\x01]`: inside a class it was the character of code 1, and never a group |
    | `[\w&&\d]`, `[!--b]` | write the class with no operation between sets |

  Every condition is built with its form, so a test that builds each form of yours finds them all.

### To 2.0.0-rc.52

- **A cache adapter that refuses to clear one entry, and still answers, no longer stops the others.** It says so with `false` and with no exception to its logger. The library clears the other entries, and tries that one again after 30 seconds, at the next write or clearing of the same process. One that only reads does not try again, and its old value stays until it expires. The first reading after a pause of the cache may wait for an entry that is held. An exception told to the logger still pauses the whole cache. An application changes nothing. In an adapter of yours, tell an exception only when the cache does not answer.
- **`CacheAdapterConformanceTestCase` has one more clause,** `aClearingThatIsRefusedStopsNoOtherAndIsTriedAgain`. It runs with no change in your suite. To prove it with your backend, override `refuseToClear()`.

### To 2.0.0-rc.50

- **A commit that gave no answer says that the data may have been saved,** and so does a transaction that the database ended by itself. The message of the `MiddagPersistenceException` is another one. Look at the data before you repeat the operation. The cache is cleared in both cases. When the application throws an exception of its own after the database ended the transaction, the caller gets that one, and the log has the warning. A `PdoConnectionAdapter` that you build by hand has no log, so nothing says it there.
- **`dropIndex()` of `SqliteSchemaBuilderAdapter` and of `DbalSchemaBuilderAdapter` refuses an index that has the name you say, and not the name of the table before it.** It did nothing, and said nothing. Drop it with SQL.

### To 2.0.0-rc.49

- **`columns` is refused in an index and in a key of a schema descriptor.** Write `fields`. The error names the table, and comes before any table changes.
- **`dropIndex()` always needs the columns of the index,** as its third argument, and refuses when the index with that name covers others. An index that does not exist is still not an error, and with MySQL a failure of the database now is one. In an adapter, extend `SchemaIndexConformanceTestCase`.
- **`dropIndex()` refuses every index with an expression,** such as `lower(name)`. Drop it with SQL.
- **`htmlBootstrap` receives the page, its JSON and the request.** Take the third argument out, and write the JSON in a `<script type="application/json" data-page="app">`, where it is already safe. A closure given straight to `InertiaFactory::setHtmlBootstrap()` receives the first two.
- **A message that a version before 2.0.0-rc.41 put in the queue is not read any more.** Run or remove the ones that wait, and the ones in the failures, before the update.
- **The value of an entity wins over a general one, in every source.** It lost to a general one in the environment. In an adapter, `ConfigResolverConformanceTestCase` asks for `createResolverWithAFixedGeneralValue()`. **The answer changes with no error,** so list who is affected before the update, with [the script below](#settings-that-change-in-200-rc49).
- **`messenger:failed:retry <id>` with no terminal repeats nothing without `--force`,** and ends with 3. A script that repeats by itself passes `--force`.
- **A body of another format, such as XML, is a 415 and not a 400** in a form, an `AbstractFormRequest` and `RequestPayload`, as in an `AbstractController`.
- **A form larger than `post_max_size` is a 413.** It was a 403 of the CSRF token, or an error in each field. JSON over that size is still read.
- **The id of a request has 32 characters, and had 16.** Make room for it where you keep it. One of another length is still valid.
- **`PasswordHasherInterface` is bound to `UnicodePasswordHasher`,** and `NativePasswordHasher` is no more a service. Every hash that is kept still opens. In the sign-in, call `rehash()` in the place of `needsRehash()` and `hash()`: see [Password hashing](API-STABILITY.md#password-hashing).
- **A `PasswordHasherInterface` that a compiler pass binds stops the container from compiling.** Bind it before the framework defaults, or wrap it: see [Password hashing](API-STABILITY.md#password-hashing).
- **A wrong password that is not in Unicode NFC costs two slow checks.** Who limits the attempts counts on two.
- **13 types, and the constructors of the public listeners and of `FormValueResolver`, are `@internal` now.** They work as before. Do not use them from outside: the [list](API-STABILITY.md#consumer-breaks-in-200) has the names.
- **`#[Lock]` of Symfony 8.2 on a route is refused when the routes load.** It did nothing: no request ever waited. Take the lock in a route middleware, or in the action.
- **A `matches` condition that the server cannot read is refused when the field is built,** with the reason. It never matched. `[\s\S]` is read now, so a condition that has it starts to match.
- **A required field that `disabledWhen()` turns off is not asked for by the server,** as on the screen.
- **A `textarea` and a rich text arrive with `\n` in each line break,** and never `\r\n`. It counts as one character.
- **An error tool gets the cause of a recurring command that fails by hand,** and no more the `HandlerFailedException` around it. A rule of the tool that names that class changes.
- **`middag-io/moodle` 2.0.0-rc.39 and `middag-io/wordpress` 2.0.0-rc.27 are the lowest that run with this version.** Composer refuses an earlier one. Update them together.

#### Settings that change in 2.0.0-rc.49

For an application with no host that gives values to `EnvConfigResolver`. The adapters have
a list of their own.

Save the script in the project, put in `$file` the values that the application gives to
`EnvConfigResolver`, and run it **with the version that is installed today** and with the
environment of the server:

```php
<?php

// Fill $_ENV here as the application does, for example from a .env file.
$file = []; // the values given to EnvConfigResolver

foreach ($file as $name => $own) {
    for ($end = strrpos($name, '_'); $end; $end = strrpos(substr($name, 0, $end), '_')) {
        $general = substr($name, 0, $end);

        if (isset($_ENV[$general]) && ($_ENV[$name] ?? '') === '' && $own !== $_ENV[$general]) {
            echo $name, ' wins over ', $general, in_array('', [$own, $_ENV[$general]], true) ? ', only where the setting accepts a blank' : '', PHP_EOL;
        }
    }
}
```

It says the names and never the values. It may name too much: `PAYMENT_KEY_MODE` looks like
the entity `mode` of `PAYMENT_KEY`. To keep the general value for an entity, take its own
value out of the file, or put the variable of that entity in the environment.

### To 2.0.0-rc.48

**A full page visit says when the action accepted what was sent.** On an Inertia visit with
POST, PUT, PATCH or DELETE, the 409 with `X-Inertia-Location` that the action answered
carries `X-Middag-Accepted: 1`, so the client leaves the page without asking about what was
typed. It does so for a redirect to another site and for `InertiaAdapter::location()`. The
answer of the access check, of a route middleware or of an exception does not carry it, nor
does one that keeps validation errors for the next page. Without the header the client asks,
as before.

What to do: nothing in most applications. The library sees only the validation errors that
`redirectBack()` and the validation keep. An action that saved nothing and still sends the
person to another page sets `X-Middag-Accepted: 0` in its answer, and the library leaves it
as it is. That is an action that refuses with only an error message (`flash()`), that keeps
its field errors in a session key of its own, or that closes the session before it answers.

**The page knows when a form erases its hidden fields.** With `clearsHiddenFields()`, the
`meta` that the form renderer gives has `clearsHiddenFields: true`, and the page can say so
before the person saves. `props['meta']` is an object now, also when it is empty; it was an
empty array, which reached the page as a list.

What to do: a page that gives the props to `BlockBuilder::formPanel()` one by one passes
`meta` in `$data`, with `errors`. **This breaks code that treats `props['meta']` as an
array:** `$meta + [...]`, `array_merge($meta, ...)` and `$meta['x'] = ...` are now a fatal
error. Cast it first: `(array) $form['meta'] + [...]`.

**A notice waits for the page that shows it.** The messages of `flash()` were read when a
request began, so an answer that shows no page lost them: a partial reload of another prop,
a new version, an error, a file. They are read now only by the page that has the `flash`
prop in its answer, and until then they wait in the session. A page that the client or the
browser asks for ahead (`Purpose: prefetch`) has an empty `flash` and leaves them too.

**The validation errors pass through a new version.** After a deploy, the visit that follows
a refused form gets the 409 of the new version, and the page that the browser loads again
has the errors. They were lost. A page asked for ahead, or a `HEAD`, leaves them too.

What to do: nothing in a page of Inertia. Code that reads `InertiaManager::getShared()['flash']`
gets a closure now, and calling it spends the messages. A page that is not of Inertia and
shows the notices reads them from the session, with `getFlashBag()->all()`; one that does not
show them leaves them for the next page.

**A recurring command that a person repeats takes the turn of its schedule.**
`messenger:failed:retry` ran it even when another run was going on. Now it repeats nothing
then, says so and ends with 3, and the message stays in the failures with the same id.

What to do: a script that repeats failures reads the 3 as "try later". `--redispatch` of
Symfony 8 is refused for a recurring command.

### To 2.0.0-rc.47

**A redirect to another site is a full page visit.** On an Inertia visit, a redirect to
another scheme, host or port answers 409 with `X-Inertia-Location`, and the browser opens
the page there with a GET. Before, only `InertiaAdapter::location()` did it, and a common
`redirect()` to a payment page did not arrive. The cookies and the other headers of the
redirect stay. A redirect inside the site, and a request that is not an
Inertia visit, do not change.

What to do: nothing in most applications. A test that expects 302 or 303 there expects 409
now. `InertiaAdapter::location()` is still the one for a page of this site that is not an
Inertia page.

### To 2.0.0-rc.46

**`sum()` and `avg()` of the query builder may give a text.** A `decimal` total came as a
`float`, which loses the last digits of a large amount. Now a total with a decimal point,
or too large for an `int`, is the text that the database gave, such as `'1234.50'`. A
whole number is still an `int`, and SQLite still gives a `float`. An average always has a
decimal point in MySQL and in PostgreSQL, so it is a text there, also of a whole column.

What to do: where the code declares `float` or `int` for the answer, or compares it with
`===`, take the text too. Calculate money with it as text, or cast it to `float` where a
rounded number is enough.

**Of two `requiredWhen()` in one field, the last one counts on the server too.** The
screen already received only the last. The server asked for the field when any of them
held, so it refused a form with nothing marked on the screen. What to do: a field with two
has only the last one now, so it may be empty where the first one asked for it. Write one
condition that says both, such as `In` with a list, or a rule in the action.

**A recurring command that goes to a queue has one run at a time.** With
`#[RecurringCommand(transports: ...)]` the turn ended when the command was sent, so the
next run started while the one before was in the queue or running. Now the next one is
skipped, with a warning in the log, until the work ends, fails for the last time, or gives
no news for the total time of its type, 24 hours at the most.

What to do:

- nothing in an application with no host whose schedule already has `ScheduleOptions`. Its
  state now keeps this turn too, so read what happens when that cache is emptied
  ([the guide](docs/worker.md#a-recurring-command-that-goes-to-a-queue));
- a command that must start again while the one before still runs: do not count on the
  schedule for that. Let the scheduled command dispatch the work, in one message for each part;
- see that a worker reads the queue. With none, the schedule waits up to those 24 hours;
- an adapter of a host: bind a `RecurringTurnStoreInterface` that passes
  `RecurringTurnStoreConformanceTestCase`, and dispatch `createEnvelope()` in the place of
  `createCommand()`. Where the host delivers a lost message again or gives it up by itself,
  say so with `QueuedTurns::goesOn()` and `ended()`. Without the store, nothing changes.

**The text of an error of sending an e-mail is ours, in every
transport.** The class and the code of the exception do not change, and
`getDebug()` has what the other side wrote. What to do: nothing, unless the code reads the
text of the exception; read the class, the code or `getDebug()`.

### To 2.0.0-rc.45

**The framework declares a place of personal data: the messages of the `doctrine://`
transports, with the name `middag.messages`.** An application with such a transport has
one more name in the answer of `PersonalData`. A copy lists the messages that the person
sent, with the name and the time only, and an erasure answers that they are kept
(`only_sent`). What a message carries leaves, or is erased, only when the message says
whose it is, by the new `PersonalMessageInterface` ([Data of a person](docs/personal-data.md)).

What to do:

- a message that carries data of a person, and not only ids, implements
  `PersonalMessageInterface`;
- **if you already declared a place over that table, change its name to
  `middag.messages`.** Yours is then the only one: nothing is counted or erased twice.
  With another name both answer. A row is erased only once, but one that stays is in
  both answers, and one that yours erases may be in the other as kept;
- a test that compares all the names, or the whole answer, has one more.

### To 2.0.0-rc.44

**A text and a list that a DTO reads have a limit too: 10,000 characters and 1,000
items.** An input with no declared limit now has one, the same as a field of a form.
It holds for a DTO of `#[MapRequestPayload]` or `#[MapQueryString]` and for what a form
request declares, also in a list inside a list, in a map and in an object inside the
DTO. Characters are counted, not bytes. Over the limit the answer is the 422 of every
other error, with the path of the value, such as `tags.3`; `#[MapQueryString]` keeps its
own status, a 404 when the attribute says no other.

What to do, **before you update: look for the long texts and lists**, such as the body
of a message, a rich text, a file sent as base64 or an import of many rows. Where more
is right, say how much, on the property or in `rules()`:

- `#[Assert\Length(max: 100_000)]` on a text;
- `#[Assert\Count(max: 5000)]` on a list or a map;
- `#[Assert\All([new Assert\Length(max: 100_000)])]` for each text of a list;
- `max: PHP_INT_MAX` where there is no limit to say;
- a smaller one goes on as any rule: `Length(max: 200)` refuses from 201 characters;
- a list inside an object, such as a property of the class `Tags` with the list in it:
  `Count` on the property does not reach the list. Put it on the property of `Tags`;
- a text whose only rule is `WordCount` stops at 10,000 characters too: add a `Length`;
- a body that is itself a list, `#[MapRequestPayload(type: Row::class)] array $rows`, has
  no place to say it. With more than 1,000 rows, read a DTO with the list in a property.

The limits are read before the rules, and the rules do not run on a value over the
limit, nor on the DTO as a whole then. What an object of a class of PHP keeps
(`ArrayObject`, `ArrayIterator`) is not read: say its limit in a rule.
An object that you give to the validator by yourself does not change.

**What was written to a file store is compared with what was given, by default.**
`LocalFilesystem` and `FlysystemFilesystem` read each file back and compare its SHA-256.
One that differs is a `ContentsChangedException`, with the status 500. `LocalFilesystem`
had it, off by default. It costs one more read of each file, which in a remote store of
Flysystem is one more download.

What to do: nothing. Where the cost does not pay, `compareAfterWrite: false` in the
constructor turns it off. In Flysystem the comparison comes after the file has its name,
and the library removes nothing: the file stays in its place, the message of the
exception says so, and who called decides whether to remove it or to write it again.
The account of the store has to be able to read too. When it only writes, each write
fails with "was written, and could not be read back", the file is there, and trying
again answers that it already exists: give the account the right to read, or turn the
comparison off.

### To 2.0.0-rc.43

**A mail transport or an HTTP client that `$container->set()` gives ready stops the
start.** Since 2.0.0-rc.42 the library puts its own service around
`Symfony\Component\Mailer\Transport\TransportInterface`, and around
`Symfony\Contracts\HttpClient\HttpClientInterface` in a container that knows the
transaction. Symfony cannot do that with a synthetic service. The start already stopped,
and now the error says what to do.

What to do: in place of `setSynthetic(true)` and `set()`, register a definition with a
class or with a factory. The factory may return an object that already exists.

### To 2.0.0-rc.42

**`StandaloneApp::create()` is closed when you say nothing.** `debug` is `false` and
`accessDefault` is `RequireLogin` by default; both were required. `authenticator` comes
second, before `debug`. What to do: a call with named options needs nothing. A call that
passes them by position has to swap the second and the third.

**Out of production, no e-mail goes to a real person.** With no host, in every
environment that is not production, `staging` too, each message goes to the address of
the new option `mailSafeAddress` and to nobody else. Without the option nothing is sent,
and the log has a warning for each message. In Moodle and in WordPress nothing changes:
a host that says nothing is a production. Two ways go around it: a mailer that you build
by hand with `MailerFactory`, and a listener of `MessageEvent` that gives the message
another envelope.

What to do: pass `mailSafeAddress` in the environments where somebody reads the
messages. In a test that looks at who receives a message, bind
`Middag\Framework\Mail\MailDestination::everyone()` over a transport that only keeps
it. What to do, in an adapter: when the host declares an environment that is not
production, bind `MailDestination::only($address)`.

**The line of a channel says the way in, and never the network address.** The part
`[origin]` of a line of `LoggerFactory` had `ip:203.0.113.7` in a request. It now has
`web` or `rest`, and `task` or `cron` for the work of a worker. A command goes on
being `cli`. The address of who asked is data of that person.

What to do: change what reads `ip:` in the log. An application that needs the
address binds an `OriginResolverInterface` of its own, and says for how long the log
is kept.

**What follows the `?` of an address is not written in the log.** The line has
`https://api.example.org/orders?[REDACTED]`, in the message and in a field. Before,
only the value of a parameter with the name of a secret was hidden. What to do: log
the parameter that you look for in a field of its own.

**A message that is not a fixed name loses the e-mail address in it, and the phone that
begins with `+`.** `order 42 of ana@example.org` becomes `order 42 of [REDACTED]`. The
same holds for the message of an exception and of each one before it. A phone with no
`+` is not told from another number, and stays. In a field, the name
of the field still says what is hidden. What to do: nothing. A line with a fixed
name and fields (`order_failed`, `['orderId' => 42]`) is found more easily.

**A word with letters and digits after `key` or `token` is hidden in a text,** as in
`key k-111 refused`, also in the error that a command shows.

**A field cannot have a name of the trace.** `level`, `requestId`, `version` and
`environment` in the context of a line leave it, because the trace has them. `event`
leaves when it is the name of the line. What to do: give another name to a field of
yours, such as `documentVersion`.

**Every text with no translation is said in the log,** once for each version of the
application and each language, and not only the label of a field. With no `version`, it
is said once a day. One request says at most 20, and one line more says that there are
others. After 1,000 texts of one language, the rest of that version is not said. It holds for the translator of an application with no
host.

**The mark of a new version has the level `warning`,** and it had `info`, which the
log of production does not write.

**`middag:log:debug app` is refused where it changed nothing:** in a host, and in an
application that gives its own logger. What to do: name the module of a channel, or
change the level of that logger.

**An object that has itself inside is written with `[circular]`** where it begins
again, and it had `null`.

**The message of a failure of the database no longer has the text of the server.** It
is `SQL execute failed.`, and it had the text of the driver after it. That text can
hold what a person wrote. The cause (`getPrevious()`) is still a `PDOException`, with
the SQLSTATE in `getCode()` and in `errorInfo`. Its text, and `errorInfo[2]`, keep the
names of the table, the column or the key when the sentence of the server is one that
the library knows. Any other sentence leaves whole, and `errorInfo[2]` is null: the text
of a trigger, a server in another language, a column that does not exist. The number of
the error stays in `errorInfo[1]`.

What to do: look for code that reads the message of a `MiddagPersistenceException`.
Catch `MiddagDuplicateRecordException` for a repeated key, and read the SQLSTATE of
the cause for the rest. The failure of a cursor in the middle of the reading, of the
beginning of a transaction and of its commit is a `MiddagPersistenceException` too,
and it was a `PDOException`.

**A `transaction()` inside another one works in a `PdoConnectionAdapter` built by
hand.** It is part of the outer one: both are saved together, and the failure of the
inner one undoes both. Before, the inner call was refused by PDO, and code that caught
that error saved the rest.

**An e-mail or a call to another system is refused inside a transaction.** It holds for
`transaction()`, `executeAtomic()` and `executeGraceful()` of the services of the
container, with no host, in Moodle and in WordPress, and not for a `PdoConnectionAdapter`
that you build by hand. The mailer and the HTTP client of the container throw
`OutsideInTransactionException`, nothing leaves, and the transaction is undone unless
your code catches it. A worker does not try such a message again: it goes to the
failure transport.

What to do: look for `send()` of the mailer and for `request()` of the client in what
runs inside a transaction, the listeners of model events too. When the library opened
the transaction, choose one:

- `$transactions->afterCommit(fn () => $mailer->send($email))`, when it may be lost if
  the process dies right after the commit;
- a message to a queue in the same database (`doctrine://`), sent inside the
  transaction and saved with it, when it may not be lost. The handler sends it. Any
  other queue, such as Redis, has the message at once, also when the transaction is
  undone: send it in `afterCommit()`;
- the call before the transaction, when the row needs the answer of the other system.

When the host or other code had opened a transaction around the call of the library, the
library does not see how that one ends, and the work of `afterCommit()` does not run:
only a line of the log says it. Use the queue in the same database, which in Moodle is
`moodle-adhoc://`. The message of the exception says which of the two it is.

What to do, in an adapter that opens a transaction in `transaction()` or in
`executeAtomic()`: run the work with `AfterCommitQueue::during($work, ...)`, also when
the host already has one open. The refusal asks `AfterCommitQueue::isInside()`.

There is no option to turn it off. Inside `transaction()` and `executeAtomic()` nothing
leaves, also when Moodle, WordPress or your code had opened a transaction before. Where
nobody called the library, that transaction does not count. Not seen: a client that you build by hand,
`wp_mail()` and `email_to_user()` called directly, and the writing of a file.

**A redirect no longer sends a write to another address.** A POST, a PUT, a PATCH or
a DELETE that got a 307 or a 308 was sent again, with its body, to whatever address
the answer named. It now goes on only within the same scheme, host and port. A GET or an
OPTIONS that has a body follows the same rule. To another, the call throws, the message says to which origin it was sent, and
`UnknownOutcomeException::isCauseOf($failure)` is true: the first server had the
request, and nobody knows whether it was done. It is not repeated.

What to do: configure the final address. When the other system really sends writes to
a second address, name it, in the call or in the options of the client:
`['extra' => ['redirect_origins' => ['https://eu.api.example.org']]]`. Write the whole
name of the host: `*` is refused. The
credentials do not go to it, as before.

What to check: a POST that gets a 301, a 302 or a 303 becomes a GET with no body, as
before and as in Symfony. The call ends well, and the write did not reach the new
address. Configure the final address there too.

**An address with a user or a password inside is refused,** as in
`https://user:secret@api.example.org`, also in `base_uri` and in a redirect. What to
do: give them in the option `auth_basic`.

**In production, an application with no host sends every request in clear to https.**
A read receives a 301 and the rest a 308. It holds for `staging` too, and not for
`dev` and `test`. Before, it was only with `redirectToHttps: true`.

What to do before you update: behind a proxy that ends TLS, declare the address of the
proxy in `trustedProxies`, and check that it sends `X-Forwarded-Proto: https`. Without
that, the redirect repeats and no page opens. Where the server in front already does
it, turn it off with
`securityHeaders: new SecurityHeaders(redirectToHttps: false)`.
`SecurityHeaders::$redirectToHttps` is a `?bool`, and it was a `bool`: null, the
default, does it in production. Code that reads it handles null.
"Production", in `docs/standalone.md`, has the lines for nginx.

**The page to come back to after the login has more rules.** An address with a segment
`.` or `..`, or longer than 2,048 bytes, is not kept, and the person goes to the
default page. It holds for `redirectBack()` and for the return of a form with errors
too. What to do: nothing, unless a page of yours has a longer query.

**An e-mail with a line break in the subject, or with a page and no plain text, is
refused.** It throws `Middag\Framework\Mail\UnsendableEmailException`, nothing leaves,
and a worker does not try it again. What to do: take the line breaks out of a subject
that has a text somebody typed, and call `text()` beside `html()`.

**Each e-mail that is accepted leaves a line in the log**, of level info, with the id
of the message and the number of recipients. What to do: nothing.

**A command that asked with nobody to answer ends with 3.** With no host and no terminal,
a yes or no question receives no. A command that asked, received no and ended with 0
now ends with 3. The console names its `--yes` or `--force`, and a command with neither
is told to run in a terminal. What to do: a schedule
or a script that looks at the code sees 3 where the work was not done.

**An area of the cache keeps an entry for a little less, and what does not exist for much
less.** The period is the maximum: each entry ends up to one tenth of it earlier, at
random. An area that accepts `null` keeps what does not exist for one tenth of the
period, or for the `absentSeconds` that you say:

```php
CacheArea::ofCustomer('course', seconds: 300, accepts: fn (mixed $value): bool => $value === null || is_array($value), absentSeconds: 60);
```

It is refused when it is shorter than 1 second or longer than the period, and in an area
that does not accept `null`.

**A PDF opens in the browser where the route says it.** `FileResponse::pdf()` does it,
and its content is checked: what is not a PDF is a download there too. In the other
routes a PDF is a download, as before.

**A write that the store changed has an exception of its own.** With
`compareAfterWrite: true`, it is a `ContentsChangedException`, which is a
`MiddagInfrastructureException` as the other failures are.

**The temporary file of a process that died in the middle of a write leaves after a day.**
Its name is `.write-<16 letters and digits>.tmp`, and one write in a hundred looks for
them in its folder. A disk whose clock is more than a day away from the one of PHP can
lose the temporary file of a write that is going on, and that write fails. `write()` refuses a path with such a name. What to do: remove by hand
the ones that a version before this one left, `.<16 letters and digits>.tmp`.

**A file can be checked before it is written.** `FilesystemInterface::write()` has a
fourth argument, `?string $sha256 = null`: the digest that the sender says. Contents
with another one are refused with a `DigestMismatchException` (status 400, code
`digest_mismatch`), and nothing is written or replaced. A digest that is not 64
hexadecimal digits is an `InvalidArgumentException`: check what a client sends first.

What to do: a call of `write()` changes nothing. A class that implements
`FilesystemInterface` adds the argument, or PHP stops when it loads the class, and
begins `write()` with `DigestMismatchException::check($contents, $sha256)`:

- **Moodle** (`MoodledataFilesystem`): it hands the call to `LocalFilesystem`, so it
  only passes the argument on, and that one checks.
- **WordPress** (`WpPrivateFilesystem`): it writes by itself, so it calls the check
  first, before it resolves the path or creates the temporary file.

`FilesystemConformanceTestCase` has a clause for it.

**The erasure of a person says two things more.** `PlaceErasure` has `detached`, for a
thing of others that no longer points to the person, and `expiring`, for what is gone
by itself, by the number of days. Both are in the answer as JSON and in the log.

`nothingToErase()` is false when something was detached, and stays true when things only
expire.

What to do: nothing breaks in a place. One that counted a detached thing as anonymous
moves to `PlaceErasure::of(detached: 1)`, and one that gave a reason such as "ends by
itself" moves to `withExpiring(days: 7)`. A test that compares the whole answer has the
two new fields. The adapter of a host shows them: in WordPress the eraser counts
`detached` as removed and says what expires in a message, as it does for what is kept;
in Moodle the tool of the host shows no numbers, so nothing changes.

**A field that a request does not have can be refused.** With
`#[MapRequestPayload(serializationContext: ['allow_extra_attributes' => false])]`, an
extra field is a 422 with `validation.unknown_field` under its name, and
it was a 500. Without that context nothing changes: the field is left out.

**A body in XML is a 415 in an `AbstractController`,** and it was a 400. It holds for each
body that says that it is neither a form nor JSON, when it cannot be read as JSON. One
that can is read, as before. What to do: a client that looks at the
400 for this looks at the 415.

**A form with an error shows each text as it was typed.** `AbstractForm::state()` has the
spaces that the person typed, so a name with only spaces no longer comes back empty.
`validated()` is as it was, without them. What to check: code of yours that saves from
`state()->values()`. It reads `validated()`.

**A form whose field has no label does not open.** The page is not built, and the error
says the form and each field. A hidden field and a static text go without one. Before,
the field appeared with no name, and a screen reader said nothing about it.

What to do: open each form once, or look for a field with no `label()`, and for a
`#[Field]` with no `label`. The library does not make a label from the name of the
field: nobody chose that text for a person.

**`middag-io/ui` is required from 2.0.0-rc.16.** A table shows as active only an order
that it declares: a sortable column, or the default of `CrudBuilder::sort()`. Give it the
same default as the list:

```php
$order = (new ListOrder(['name' => 'name', 'since' => 'created_at'], 'since', 'desc'))->asked($sort, $direction);
CrudBuilder::for(Order::class, 'orders')->sort('since', 'desc')->build('index', ['sort' => $order->toArray(), 'rows' => $page->items()]);
```

**`symfony/rate-limiter` is required from 7.4.23, or from 8.1.11.** What to do: update it
with this library.

**`sentry/sentry` 5 works too,** beside the 4. The 6 is refused until it is tested. What to
do: nothing.

**With no host, a schedule has its turn until the work ends.** With symfony/messenger 8,
the turn ended before the work began, so a second run could start beside the first, by
the clock or by hand. It now ends when the work ends, well or not. A time that comes
meanwhile is skipped, with a warning, as this guide already said.

What to check: a task that takes longer than its own interval. It ran twice at the
same time, and now the second time is skipped.

**The last attempt of a message, when it is lost, says that the work may have run.**
The log has one line for each message. What to do: check the effect before you repeat
it with `messenger:failed:retry`.

**`like` compares as the server does.** This did not change, and is now written: in
PostgreSQL `ana%` does not find `Ana`, and in SQLite, and in the usual collations of
MySQL and MariaDB, it does. What to do for a search that finds both in every server:
`where(new Expression('LOWER(name)'), 'like', mb_strtolower($text) . '%')`.

### To 2.0.0-rc.41

This version has many entries. An entry that starts with "With no host" does not
touch a plugin of Moodle or of WordPress. Look at these before you update, because
what worked stops:

- a text of a form over 10,000 characters, or a list over 1,000 items ("Every text
  and every list of a form has a limit");
- a field of choice whose options the server does not know, and a form that edits a
  record ("The server checks every option that was chosen");
- `#[Cors]` with no `origins`, which is the next entry;
- code that reads the answer of `save()` or `delete()` of a repository ("return a
  `WriteResult`");
- `update()` or `delete()` of a query with no condition;
- a `try` around an inner `transaction()` ("The first failure ends the whole
  transaction").

**The label, the help and the placeholder of a field are translated on the
server.** With a domain (`->label('form.name', 'app')`), the page received the code.
It now receives the text in the language of the person. A text with no translation
shows in the reference language, and as its code when no language has it; the log
has one line for each one.

What to do: nothing. A page that translated the code by itself receives the text
ready.

**Breaks: `#[Cors]` without `origins` no longer opens the answer to every site.**
The default of `Cors::$origins` was `['*']` and is now an empty list, so no other
site reads the answer until the route names them. It also holds for the `cors`
option of `StandaloneApp`.

What to do: look for `#[Cors` and `new Cors(` without `origins`. Name the sites
(`origins: ['https://app.example.com']`), or write `origins: ['*']` when any site
may read it. The policy of a class, and of a method that a child class writes again,
also holds for the child, unless it has its own.

**A work that takes long keeps its message by itself.** Where PHP has `pcntl`,
`messenger:consume` renews the message in hand at each minute, until the total
time of its type. Before, work that passed 1 hour and did not ask for time was
given to another worker while it still ran.

What to do: nothing with `pcntl`. Without it, a handler that runs for long still
asks for time (`DeliveryTimeInterface`). What to check:

- A handler that waits for more than a minute in `sleep()`, `flock()`, a write with
  `LOCK_EX`, a Symfony lock kept in a file or `stream_select()`: the signal ends the
  wait. With `LOCK_EX` the answer is `false` and nothing is written, so check it.
  [The guide of the worker](docs/worker.md#a-handler-that-runs-for-long) says what
  each one gives. A call to another system and a query do not change.
- An application that sets a handler of `SIGALRM` when it starts: it is called at
  each renewal. Set it inside the work that needs it.
- A supervisor that passes `--keepalive`: the option goes on holding, in the place
  of this.
- The number of connections of MySQL or PostgreSQL: a work of more than a minute
  uses one more, until it ends.

**New: `ListOrder`, the orders that a list accepts.** The order in the address is
one that the list declares. An unknown one is ignored, the default holds, and the
page says which is in use.

What to do: where a screen or another system asks for a list, read it with
`ListReader`, which also sets the largest size, and take the order from
`ListOrder`. The library has no list of its own that does it for you.

```php
$order = (new ListOrder(['name' => 'name', 'since' => 'created_at'], 'since', 'desc'))
    ->asked($request->query->get('sort'), $request->query->get('direction'));
$page = $lists->read($order->applyTo(Order::query()), $number, $size);
// The table shows the order in use: 'sort' => $order->toArray()
```

**A PSR-7 response that an action returns is the response.** It went out as JSON,
with the status 200, whatever its status was. What to do: nothing. An action that
converted it by hand goes on working.

**The cache lets go of the old value before the work that waits for the commit.** A
job asked for in the transaction could read the value of before. What to do:
nothing.

**`lockForUpdate()` and `sharedLock()` run on SQLite.** They gave an error of syntax.
They now run without the lock, which SQLite does not have. What to check: code that
counts on the lock in a test with SQLite only. `PdoConnectionAdapter` now
answers true to `supports(Capability::RowLock)` on MySQL, MariaDB and PostgreSQL,
where the lock always worked.

**A record of the fallback logger is one line.** Line breaks and control
characters are written as text (`\n`, `\r`, `\x1B`).

What to check: whatever reads that log counting on more than one line per record.

**`joinRef()` refuses a relation with predicates of its own.** Before, it joined
without them. What to do: write that join with the predicates in the query.

**A form validates the files that were uploaded.** A required file field accepts
what was sent, and the limits hold in an optional one too. `validated()` gives the
uploaded file under the name of the field.

What to check: a form with a file field whose controller reads `$request->files`.

**A link inside the storage folder that leads out of it is refused.** The folder
itself may still be a link, and so may a link whose target is inside it.

What to check: a link that was put inside the folder to reach another place.

**Outside production, the console warns about failed messages that are not
kept.** A queue whose failure transport is `sync://` or `in-memory://` gives one
warning when the console starts. In production it is refused, as before.

What to do: nothing, or point the failure transport to one that keeps messages,
as production needs.

**With debug on, a filter that returns nothing gives a warning.** The log says
which callback of `HookManager` forgot its `return`, once for each. The value does
not change: the next filter still receives null.

What to do: nothing, or return the value in the filter that the line names. An
adapter that builds `HookManager` by hand passes `debug: true` where it wants it.

**A log that cannot be written no longer stops who writes it.** Without a host,
`LoggerInterface` protects every service, as it already protected the answer of
an error. So does a channel of `LoggerFactory`. The line that was lost leaves a
short one in the PHP error log, with its level and the class of the failure.

What to do: nothing, unless your code catches an exception of the logger to know
that the disk is full. Read the PHP error log for `[log] A line of level`.

**A recurring command that a person runs by hand takes the turn of its
schedule.** `middag:recurring:run` over a run that did not end does nothing and
answers 3. The log has one line that says who asked: the new `--by` option, or
the system account.

What to do: a script that reads the exit code learns the 3. When a class has more
than one `#[RecurringCommand]`, the name of the class is no longer enough: the
command lists the declarations, and `PruneCommand#1f2e3d4c` names one. Before,
the last one ran in silence. An adapter binds
`Bus\Contract\RecurringTurnInterface` over the lock that its scheduler uses, and
proves it with `RecurringTurnConformanceTestCase`.

**Without a host, a schedule needs the `schedule` option to start.** It has one
run at a time, also with two workers, and one run after the time in which no
worker was running. This is for `StandaloneApp` with a `#[RecurringCommand]` or a
task of Symfony's scheduler; the adapters do not change.

What to do: install `symfony/lock` and pass
`schedule: new ScheduleOptions($lock, $state)` to `StandaloneApp::create()`. See
[docs/worker.md](docs/worker.md). Without it, `messenger:consume
scheduler_default` stops with a message that says this. A lock on files serves one
server only.

**A failed message that is repeated and fails again is no longer removed.** It
goes back to the failure transport, and is in the list again within 36 seconds.
Before, it was removed after the third time, and at once for a failure that is
not tried again, such as a refused value.

What to do: remove with `messenger:failed:remove` what will never work. Do not
leave a worker on the failure transport (`messenger:consume failed`): it would
repeat each message without end. An adapter or a plugin with a failure transport
of its own runs `DurableFailureTransportConformanceTestCase`, which has one more
clause: after `send()`, a `reject()` of the copy that was retried must not remove
the message.

**Without a host, a schedule that names no time zone runs in UTC.** It used the
zone of the server. This is for `StandaloneApp`; the adapters do not change.

What to do: if your server is not in UTC and the hour matters, pass
`scheduleTimezone: 'America/Sao_Paulo'` to `StandaloneApp::create()`, or name the
zone in the schedule. A daily hour in a zone now runs once on the day when the
clock goes back, and at the change on the day when that hour does not exist.
`symfony/scheduler` starts at 7.4.26 and 8.1.14: in an older one, a worker that
comes back after some days off is given the oldest time it missed, not the last,
and one command declared for the same hour of two zones is taken as repeated.

**A failed message waits longer before each new attempt.** The waits are now 30
seconds, 2 minutes and 10 minutes, each with a random part of at most one fifth.
They were 1, 2 and 4 seconds. The number of attempts does not change.

What to do: nothing, if your transport names `delay`, `multiplier` or
`max_delay`: it keeps what it has. To keep the waits of before, pass
`retryStrategy: ['delay' => 1000]`. A test that lets a worker run its retries
passes a short wait of its own. `TransportOptions::defaultRetryStrategy()` now
returns the interface, `RetryStrategyInterface`.

**The libraries of the family go up together.** This version changes contracts
that the adapters implement, so Composer refuses it beside `middag-io/moodle`
before 2.0.0-rc.33 or `middag-io/wordpress` before 2.0.0-rc.20.

What to do: update them in the same command, such as
`composer update "middag-io/*"`.

**A setting says where its value came from, and a blank one goes back to the default.**
`ConfigResolverInterface` has a new method, `origin()`, and `get()` has a new
last argument, `bool $allowEmpty = false`. In every source, a blank value is no
value: the next source answers, and with none the default does. Before,
`EnvConfigResolver` gave back a blank value that the application had passed to
its constructor.

What to do: a class of yours that implements the contract adds the argument and
the method, or PHP stops when it loads the class. Code that only calls `get()`
changes nothing, except where a blank value is a valid answer: pass
`allowEmpty: true` there, to `get()` and to `origin()`.

**Work can wait for the commit.** `TransactionManagerInterface` has a new method,
`afterCommit(callable $work): void`. Inside a transaction the work runs after the
outermost commit, and never when its part was undone; outside one, it runs now. A
work that fails is told to the log and undoes nothing. A standalone application
with a database now has a transaction manager, bound to that contract.

What to do: a class of yours that implements the contract adds the method, with
`Middag\Framework\Database\AfterCommitQueue`, and extends
`TransactionManagerConformanceTestCase` in its tests. Code that only calls the
manager changes nothing.

What to check: a transaction opened outside the library, with SQL or on the
connection of Doctrine. Its end is not seen, so work asked for inside it does not
run, and the log says it. Open the transaction with the manager or with
`transaction()` of the connection.

**A handler that runs for long can ask for more time.** `DeliveryTimeInterface`
is a service of the bus: `extend(300)` keeps the message in hand for at least 5
more minutes, and does nothing where the queue has no limit. On `doctrine://`,
`Worker::keepalive()` now also accepts more than the `redeliver_timeout`.

What to do: nothing. A handler that raised `redeliver_timeout` only for itself
can call the service instead. A host receiver takes part when it implements
Symfony's `KeepaliveReceiverInterface`. It also works in a retry by
`messenger:failed:retry`.

**Each type of message says what happens when its delivery is lost, and how long
it may take.** `#[Delivery(onLost, deadlineSeconds)]` declares it on the class,
and `MessengerOptions::$delivery` (or the `delivery` option of `StandaloneApp`)
declares it for a class that you cannot change. With no declaration, the work
repeats as today.

What changes with no declaration: work has a total time of 3 days, from its
first dispatch. After it, a message does not start, and goes to the failure
transport. A message that was already in the queue counts from its first
reading, and a delay that the sender asked for is not counted. The log names,
once for each type and process, a type that is tried again and declares nothing.

What to do: declare `OnLost::Hold` on work that must not run twice, such as a
charge, and `OnLost::Repeat` on work that is safe to repeat. Give a longer
`deadlineSeconds` to work that waits for more than 3 days. A host receiver keeps
the `FirstDispatchStamp`; the receiver kit asks for it, and `CommandSerializer`
writes it. An application that wrote its own service under
`messenger.middleware.reject_redelivered_message_middleware` applies the two
rules there.

**An action that the moment does not allow has its own error.**
`MiddagConflictException` is a 409. `MiddagDomainException` stays with 400. In
the body of an error, 409 is now `conflict` and 429 is `rate_limited`; both were
`http_error`.

What to check: a client that looks for `http_error` in an answer of 409 or 429.
A code that an exception declares still comes first.

**A repeated key has its own error.** A write that repeats a primary or a unique
key raises `MiddagDuplicateRecordException`. It extends
`MiddagPersistenceException`, so a `catch` of today still works. Its message no
longer has the text of the database, which is in the `previous`.

What to do: an adapter that implements `ConnectionInterface` raises it too; the
connection kit asks for it. Code that read "Duplicate entry" or "UNIQUE
constraint" in the message catches the class.

**The bus carries who acts, and not only for whom.** While a person acts as
another one, a message now takes the two names and the limit of the entry.
`UserContextResolverInterface` has a second method, `getImpersonation(): ?Impersonation`,
and `UserContextStamp` a second argument, which is optional.

What to do: a class that implements `UserContextResolverInterface` adds the
method, and answers `null` when no person can act as another in the
application. A class that refused to send work during such an entry can answer
with the two names, and with a limit made of identifiers.

What to check: code that applies the stamp when a message is handled. It reads
`getImpersonation()` too, applies the limit, and refuses the message when it
cannot rebuild it. A worker of an earlier version does not read the second
name: it would run the message without the limit, so stop the workers of the
earlier version before the new one sends work.

**`AuthenticatorInterface` has one more method, `endAllSessions()`.** It ends
every session of a person from the next request on, and with
`keepCurrent: true` the session that asks stays. A class of yours that
implements the interface and does not have the method is a fatal error when PHP
loads it.

What to do: add
`public function endAllSessions(int|string $userId, bool $keepCurrent = false): void`.
End the sessions by the means of your host. A class that cannot end sessions
throws, and does not return as if it had ended them.

**`SessionAuthenticator` ends sessions only when a store is bound.** Nothing
changes until you bind one: the login works as before, and `endAllSessions()`
throws and says what to bind.

What to do, to turn it on in an application with a database:

1. Create the table `_middag_session_generations`. The class
   `Middag\Framework\Http\Session\DatabaseSessionGenerationStore` describes it, so
   `SchemaBuilder::registerClass()` with your migration runner creates it, or
   `(new DbalSchemaBuilderAdapter($connection))->createTable((new SchemaAttributeReader())->read(DatabaseSessionGenerationStore::class))`.
2. After that, bind `SessionGenerationStoreInterface` to
   `DatabaseSessionGenerationStore` in `config/services.php`. The order matters:
   with the store bound and no table, a request with a session fails.

[The standalone guide](docs/standalone.md#end-every-session-of-a-person) has the
code. Each request with a session then reads one row. A session that was opened
before you bound the store stays valid until the first time you end the sessions
of that person. This update itself makes everybody sign in again, with a store or
not: see "everybody signs in again once".

**The access conformance kit has four more clauses and two more methods to
write.** They check that the sessions end, that the one that asks stays, and
that nobody else's change.

What to do, in a test of yours that extends `AccessConformanceTestCase`: write
`openSession()`, which signs a user in as one more browser would, and
`actWithSession()`, which begins a request with that session. If your
authenticator cannot end sessions, return false from
`supportsEndingSessions()`: the clauses then check that it throws.

**A file is no longer written over another in silence.**
`FilesystemInterface::write()` refuses a path that already has a file, also with
the same content, with a `MiddagConflictException` (status 409, code `conflict`). It
has a third argument, `bool $replace = false`.

What to do: a call that writes the same path twice on purpose passes
`replace: true`, which is the behaviour of before. A class that implements
`FilesystemInterface` adds the argument, or PHP stops when it loads the class.

What to check: a job or a listener that may run twice for the same event and
writes the same file. Its second run now fails, unless it asks to replace.

**A store that cannot write safely refuses the write.** `LocalFilesystem` throws
an `UnsafeStoreException` in two places. In a folder that accepts no new file it
used to write straight into the file, and now the code is `store_not_whole`. On a
disk with no hard links (FAT, and some network shares) a write that does not ask
to replace is refused with `store_not_in_one_step`.

What to check: write one new file in the storage folder of each environment.

What to do: change the folder or the disk, or accept the risk for that store in
the constructor, `new LocalFilesystem($root, acceptNotWhole: true)` or
`new LocalFilesystem($root, acceptNotInOneStep: true)`. In a standalone
application, bind `FilesystemInterface` to that definition in
`config/services.php`. With a risk accepted, a path seen as taken is still
refused.

**A file can be read in pieces.** `FilesystemInterface` has a new method,
`open(string $path): OpenFileInterface`, which gives the size of the file and
its content in pieces of at most 1 MiB, whole or from one byte to another.

What to do: a class that implements `FilesystemInterface` adds `open()` and the
object it returns, or PHP stops when it loads the class. Run
`FilesystemConformanceTestCase` over it. A download that used `read()` on a large
file can send the pieces instead.

**`save()` and `delete()` of a repository return a `WriteResult`.** It says how
many rows the call changed (`changed`) and the id of a new record (`newId`).
Before, both returned nothing.

What to do: a class that implements `RepositoryInterface`, or that overrides
`save()` or `delete()` of `AbstractRepository`, declares `: WriteResult` and
returns one. With `: void`, PHP stops with a fatal error when it loads the class.
An interface of yours that declares the two again changes too. Code that only
calls them changes nothing. `changed` is 0 when nothing changed, and does not say
why: on MySQL and MariaDB a save with the same values also gives 0.

**`Model::delete()` returns `false` when the row was already gone, and then the
`Deleted` event does not fire.** Before, it returned `true` and fired the event,
as Laravel does.

What to check: code that reads `true` as "the record is not there any more", and
a listener of `Deleted` that has to run also when somebody else removed the
record first.

**`update()` and `delete()` of a query with no condition are refused.** They
throw a `LogicException` when the caller wrote no `where()`, on `QueryBuilder`
and on a query of a `Model`. Before, they ran on the whole table. A condition
that a global scope adds does not count, and neither does a group that added
nothing.

What to do: where the whole table is meant, call `updateAll($values)` or
`deleteAll()`. The global scopes still apply to both. An `orderBy()` with a
`limit()` is not a condition: write one, or call `updateAll()`.

**A source of options has two methods, and both receive who asks.**
`EntitySourceInterface::resolve()` takes a `ChoiceContext` first, and the new
`choosable()` says which of the values received may be chosen.
`EntitySourceRegistry::resolve()` takes the context after the key.

What to do: change each source of yours, or PHP stops when it loads the class.
Filter by the permission of the person, by the scope and by the values received,
and throw an `InvalidArgumentException` for a scope key that the source does not
know. `Form\Conformance\EntitySourceConformanceTestCase` tests a source. In the
address of the search, call
`$sources->searchField($form->schema(), 'student_id', $q)`: it reads the scope
from the form, and only the search term comes from the browser.

**The server checks every option that was chosen.** Before, only a static list
was checked. Now the value of an entity picker is checked against its source, the
one of `optionsFrom()` against the loaded list, and an autocomplete against its
options. A field of choice with no registered source and no list accepts no value.

What to do:

- Register a source for every `entityPicker()`, and name it with `source()`. The
  container gives the bound `EntitySourceRegistry` to the validator. Who builds
  `FormValidator` by hand passes it as `sources`.
- Declare what the list is limited to with `scope(['school' => $schoolId])`.
- Say what the record holds in each field of choice of a form that changes a
  record: `saved($record->ownerId)`, or `saved(...$record->tagIds)` in a list, on a
  select, a radio or a picker. A value that may not be chosen any more is then
  accepted when it comes back as it was, so the person can change another field and
  save. In a list, what was there stays and what is new is checked. Read it from
  the record, never from the request. Without `saved()` such a value is refused.
- What the record holds goes to the page with its name, and with `allowed: false`
  when it may not be chosen any more: the source says it for a picker, and in a
  list the value itself is the name. To give an old option a name, list it as
  `['value' => 'paused', 'label' => 'Paused', 'allowed' => false]`: it is shown,
  and accepted only from a record that already holds it (`saved()`). A client that does not read `allowed` yet shows it as any other.
- To make the person choose another one, add `mustChooseAgain()` to the field.
- Give a list to a `select` of a DTO, as `#[Assert\Choice]`, or use another type of
  field where any text is right. The `Choice` may be inside another constraint.
  When only the object can read it, such as a `callback` that names a method that
  is not static, the form accepts the value and the object checks it.
- A `select` typed as a backed enum needs nothing: its list is the cases, sent by
  their values. To accept only some, write the cases and not their texts:
  `#[Assert\Choice([Status::Open])]`. The rules of such a property receive the
  case, in the form as on the object.

**The cache of the application has areas.** `Middag\Framework\Cache\AreaCache` is
new. An area says for how long an entry is kept, whether it is of one customer or
of everybody, and what a value looks like. An entry that is broken or of another
shape counts as absent, and a cache that fails never stops the work.

What to do: nothing breaks, and the cache of the PSR-16 and of the Contracts is as
it was. For what the application itself keeps, move to an area when you touch it:

```php
private static function summary(): CacheArea
{
    return CacheArea::ofCustomer('course_summary', seconds: 300, accepts: is_array(...));
}

$cache->remember(self::summary(), [$courseId, $locale], fn () => $this->read($courseId, $locale), owner: $customerId);
```

An owner that is empty or 0 is refused: it is what a customer that nobody found
becomes, and then many would share one entry.

A host that extends `CacheAdapterConformanceTestCase` has one more clause, which
needs nothing of the adapter.

**A date of an address that does not exist is a 404.** A controller that receives a
date from the route (`DateTimeImmutable $at`) got March 2 for `2026-02-30`. Now the
address is not found. The same goes for an hour that does not exist.

What to do: nothing, unless an address of yours is built by adding to the number
of the day. Build it from a date object.

**With no host, a public page opens no session.** A visitor who has no session
gets no session cookie, no `XSRF-TOKEN` cookie and `csrfToken: null` on a route
with `#[Auth(login: false)]`, or on any route of an application with no
authenticator. The form of such a page is protected by the origin of the
request. The session begins with the first thing that has to be kept, such as the
login or a flash message, and from there the token is asked as before. Inside
Moodle and WordPress nothing changes.

What to check:

- A program or a test that read the token of a public page to post its form. It
  sends `Origin` with the address of the application instead. With no `Origin`, no
  `Referer` and no `Sec-Fetch-Site`, the answer is 403.
- An application behind a proxy: the address that it sees must be the one of the
  browser. Set the trusted proxies, or an older browser is refused.

**The first failure ends the whole transaction, with no host and inside one.** An inner
`transaction()` or `executeAtomic()` that fails undoes everything, also when your
code catches the exception. What was written before and after it is not saved, and
the outer call throws that first failure; the outermost `executeGraceful()`
returns it. Before, with no host, the inner part was undone alone, and the rest
could be saved. WordPress has one exception, which its own guide describes: the
failure of another plugin inside your transaction undoes only the work of that
plugin.

What to do: look for a `try` around an inner `transaction()` or `executeAtomic()`.

- Put what may fail alone in a transaction of its own, before or after the other
  one.
- A repeated key that may happen is not a failure when the statement accepts it:
  write it with `SqlDialectInterface::upsertClause()`, and the rest goes on.
- An adapter of yours that implements `TransactionManagerInterface` has three
  new clauses to pass in `TransactionManagerConformanceTestCase`, in the place
  of `theWorkOfAnInnerPartThatFailedNeverRuns`. It throws the first failure, and
  not the error that the host gives at the commit.

What to check: a transaction that your code begins on the connection of Doctrine.
When a `transaction()` of the library fails inside it, its `commit()` is refused
by Doctrine, and `rollBack()` ends it. Also, code that catches the failure of a
statement and then runs another one: the outer call now throws the first failure,
and not "The transaction has already failed".

**With no host, a session ends 12 hours after the login, also while it is in
use.** `SessionAuthenticator` writes the time of the login into the session, and
the server refuses the session after that time and clears it. Before, only the
cookie ended. Inside Moodle and WordPress nothing changes.

What to do: to keep another time, pass it in seconds, such as
`StandaloneApp::create(..., sessionLifetime: 8 * 3600)`, or as `lifetime` to a
`SessionAuthenticator` that you build yourself.

What to check:

- Everybody signs in again once, at the update: see the entry with this name.
- The record of a session that nobody closed is erased one day after its last
  use. The composition raises `session.gc_maxlifetime` to 86400, or to the
  lifetime when it is longer. A larger value of your ini stays: lower it to erase
  sooner. The sweep of PHP works on the whole `session.save_path`, so give each
  application a directory of its own. On Debian and Ubuntu the system sweeps with
  the value of `php.ini`: set it there too.

**A program that has not signed in receives 401, and not the login page.** A
request that sends JSON, or that asks for `application/problem+json`,
`application/ld+json` or `application/vnd.api+json`, now counts as one of a
program. Before, only XHR, `Accept: application/json` and a route with the
format `json` did. An Inertia visit does not change.

What to check: a client that sends JSON and counted on an answer for a browser.
One rule decides three things, so they change together: the 401 in place of the
303 to the login page, the body of an error in JSON, and a validation that
answers 422 with the errors in place of the 303 back.

**A route whose permission nobody declares can stop the tests.** A checker of
permissions may now also implement `DeclaresCapabilitiesInterface`, with
`declares(string $capability): bool`. With it, in the `dev` and `test`
environments, a route that requires a key that is not declared stops the start,
and the error names every such route and its key. In production only that page is
refused, as before, with a warning in the log. A checker that does not implement
it changes nothing.

What to check: after an update of the adapter of your host, run the tests. When
the start stops, declare the permission, or correct the key in `#[Auth]`.

What to do, in a checker of yours: implement the method when you know which
permissions exist. It is asked with no request and no user. A permission can
belong to another plugin: in doubt, answer true.

> **IMPORTANT for every application with no host that passed `capabilities` to
> `login()`: that list gives no permission any more.** The permissions of a person
> are now read on each request, from a source that your application binds. One that
> was taken away stops at the next request, and not when the session ends.

With a route that requires a permission, and neither a source nor a checker of
your own, the application does not start, and the error says what to bind. An
application with no such route changes nothing, and Moodle and WordPress neither.

What to do:

1. Write a class that implements
   `Middag\Framework\Http\Contract\CapabilitySourceInterface`:
   `capabilitiesOf(int|string $userId): array` returns the keys that the person has
   now, from the place where you read them before calling `login()`. Do not read
   them from the session.
2. Bind it to that interface in `config/services.php`.
   [The standalone guide](docs/standalone.md#say-who-has-a-capability) has the code.
3. Code that builds `SessionCapabilityChecker` by hand passes the source as the
   second argument.

What to check: the source runs once in each request that needs a permission, so it
has to answer fast. When it throws, the request is refused with a 403 and the error
goes to the log. `user()['attributes']['capabilities']` is still there for a menu
or a screen, with the values of the sign-in.

**With no host, the limit of requests comes before the shared props of Inertia.**
A request that the limit refuses no longer calls the services that implement
`SharedPropsProviderInterface`. They now run at 251 on `kernel.request`, after
the limit (252); the settings of `InertiaConfiguration` are still written at 384.
Inside Moodle and WordPress nothing changes.

What to check:

- A provider that counted or recorded every request: it does not see the refused
  ones.
- A listener of yours on `kernel.request` above 251 that reads the shared props:
  they are not there yet. Give it a priority of 250 or below.
- An error page of yours that is built with Inertia: on a 429 it has no props of
  the providers.

**With no host, everybody signs in again once, at the update.** The server now
keeps each session under the hash of the value of the cookie, and never under
the value, so the sessions that were open are not found. They also do not say when they
began, which the limit of 12 hours needs. What was in them, such
as a cart of a visitor, is not found either. Inside Moodle and WordPress nothing
changes.

What to do: nothing. The handler that your PHP configuration names in
`session.save_handler`, such as `files` or `redis`, goes on keeping the sessions
in the same place. The records of before are erased by its sweep.

What to check:

- A script outside the application that opens the same session with
  `session_start()`, or a tool that looks for a record by the value of the
  cookie: the record is now under `hash('sha256', $id)`.
- `session.upload_progress` of PHP: its data is no longer in the session of the
  application, because PHP writes it before the application starts.
- Servers that run the two versions at the same time during the update: a person
  who passes from one to the other signs in again.

**`save()` and `delete()` of a `Model` refuse the row of another customer.** A
record that was read under a global scope, such as the one of the customer, is
written under it too, and `MiddagNotFoundException` is thrown where the write is
refused. Before, the write went by the id alone.

What goes on being written:

- a record saved or deleted while the scopes give the same conditions as when it
  was read;
- a record that its own change took out of a scope, such as an archived one,
  saved again for the same customer.

What is refused:

- another customer than the one of the read, or an id changed to one that the
  scope hides, also for a record that the instance created, that was serialized
  or that was built by hand;
- a record that left a scope whose values change by themselves, such as one over
  the time of now;
- a row that somebody else changed meanwhile, in a column that a scope compares
  by `=`, `IN` or `IS NULL`. A model with such a scope asks the database once more
  before a write, and the write by id carries the values it knows, so a change
  between the two is not written over.

What is not seen: a change by somebody else when the scope has another kind of
condition, or compares a column that the model did not read.

What to check: a worker that keeps records while it goes from one customer to the
next. Write each record while its customer is the current one. To write across
scopes on purpose, read the record with `withoutGlobalScopes()->find($id)`.

**Breaks: `save()` of a `Model` whose row is gone is an error.** When somebody else
deleted the row after it was read, `save()` throws `MiddagNotFoundException`, and the
events `Updated` and `Saved` do not fire. Before, it answered `true`, and what was
written was lost.

What to do: nothing where a 404 is the right answer. A job that saves a record that
another one may have deleted catches the exception.

**`fresh()` and `refresh()` of a `Model` read under the global scopes.** A row
that a scope hides, such as the one of another customer, is `null` for `fresh()`,
and `refresh()` throws `MiddagNotFoundException`. `refresh()` also throws when the
row is gone. Before, both read with no scope, and `refresh()` kept the old values
when there was no row.

What to check: code that reloads a record that it read with
`withoutGlobalScopes()`, or that its own change took out of a scope. Read it with
`Post::query()->withoutGlobalScopes()->find($key)`.

**A `Model` keeps an instant in UTC.** The casts `datetime` and
`immutable_datetime`, and `created_at` and `updated_at` of `$timestamps`, are
converted to UTC when they are written, and what is read is in UTC. Before, an
instant was written with the hour of its own zone and read in the zone of the
server, so one that came from another zone came back hours away. A `date` is
never converted. The value that you read is a `DateTimeImmutable` in UTC.

What to check: the zone of PHP (`date_default_timezone_get()`) where the
application runs.

- In UTC, which is the default of PHP, the rows that you have keep their meaning.
  Only an instant that was recorded from another zone was already wrong, and it
  stays as it is.
- In another zone, the instants that you have were recorded with the hour of the
  server, and are now read as UTC, hours away. The update does not change them.
  Convert those columns once, when you update, and only the rows that you know
  were recorded that way.
- A text that names no zone, such as `2026-03-04 05:06:07`, is now in UTC when you
  assign it. Pass a `DateTimeImmutable`, or a text with its zone.
- Convert to the zone of the person where you show it: `->setTimezone($zone)`.
- A condition compares with the text that is in the table, which is now in UTC.
  `where('created_at', '>', date('Y-m-d H:i:s', $since))` compares with the hour of
  the server and is wrong by some hours. Write
  `where('created_at', '>', gmdate('Y-m-d H:i:s', $since))`, or, from an object,
  `$since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')`. For "since
  the beginning of the day of the person", take that instant in the zone of the
  person first, and then convert it.

**With no host, the library records the version of the tables.**
`MigrationRunner` has a new method, `upgradeTo(int $version)`. It installs,
upgrades from the version that is recorded, and records the new one only when
everything ended well. A run that died halfway records nothing, so the next one
does it again.

What to do: in an application with no host, call `$runner->upgradeTo($version)` in
the place of `install()`, `upgrade()` and `setInstalledVersion()`. The three still
work as before, and to record the same version again changes nothing. Do not call
it in Moodle, where the host records the version.

What to check: a class of yours that extends `MigrationRunner` and already has a
method with this name.

**A cache that failed is not asked again for 30 seconds.** Meanwhile it counts as
empty: the application reads its source, and nothing is kept. What was cleared
in that time is cleared when the cache comes back. The other pages of the same
server do the same: a small file, in the cache directory of the application or in
the temporary one of the system, tells them. It holds for who receives the
cache by a contract: `Psr\SimpleCache\CacheInterface`,
`Symfony\Contracts\Cache\CacheInterface` or `AdapterInterface`. The three are
now a guard of the library around the pool. The service `cache.app` is still the
pool that was bound, of its own class, and has no pause.

What to do: nothing, in most applications. To use another number, set the
container parameter `middag.cache.failure_pause`, in seconds; 0 turns the pause
off.

What to check:

- Code that receives `AdapterInterface` or the cache of the Contracts and tests
  its class, such as `instanceof RedisAdapter`: inject the service `cache.app`.
- A connection to a cache server that is opened when the pool is built. If it
  fails there, the pool does not exist and nothing can pause it. Open it lazily,
  as with `RedisAdapter::createConnection($dsn, ['lazy' => true])`.
- An adapter of yours: let the exception of the backend leave the `do*()` methods.
  `AbstractAdapter` catches it and tells it to the logger, and that is how the
  failure is seen. In the cache kit, override `breakBackend()` to prove it.

**Inside a transaction the cache is neither read nor written.** Before, a value
stored inside a transaction stayed in the cache after a rollback. Now a read
inside one goes to the source, a value stored there is not kept, and an entry
that was cleared or stored again leaves the cache after the commit. When the
transaction is undone, the cache stays as it was. It holds in a standalone
application with a database, for who receives the cache by a contract. The
service `cache.app` is the pool that was bound, and knows of no transaction.

What to check: code that stores a value inside a transaction and reads it back
from the cache there, or that counts on finding it right after the commit. It
reads the source. Inside a transaction opened by hand, on Doctrine or on PDO, an
entry is cleared at once, because the end of that transaction is not seen.

What to do, in an adapter of a host, or in an application that brings its own
connection: bind the `AfterCommitQueue` of your transaction manager as a service,
under the name of its class. Without it the cache works as before. The cache kit
has two clauses about this, and an adapter that passed the kit has nothing to
write for them.

**New: `decimal:N`, the cast of a `Model` for an exact number.** It gives a text with
N decimal places, such as `"10.40"`, also where the driver gives a number or drops
the zeros, and rounds a place too many as the database does. No column changes, and
the approximate types stay as they are.

What to check: money that is kept in a `float` column, or read with the cast `float`.
Declare the column as `decimal`, and read it with `decimal:2`. A column that exists
does not change by itself. In SQLite a `decimal` keeps about 15 digits.

**A field that its condition hides is not required, and a value sent for it is
left out.** The server applies `visibleWhen()` and `hiddenWhen()` again, to the
values received. `validated()` has no key for a hidden field. Before, a required
field that was hidden stopped the form, and a value sent for it was accepted.

What to do: where the code that saves reads `$form->validated()['company_name']`,
test the key with `array_key_exists()` and write only what is there. Do not fill
the gap with `?? null`: it would erase what the record holds.

What to check:

- A program that posts to a form without a page. It sends the field that decides,
  such as `kind`, or the ones that depend on it are left out.
- A field that depends on another hidden field. That one is read as empty. The
  React client does not send it, though it still holds its value; then a field
  that depends on it and was sent was on the screen, and its value is accepted.
- A field with two `visibleWhen()`, or two `hiddenWhen()`. Only the last one of
  each counts, as on the screen.

**A condition gives the same answer on the server and on the screen.** The server
hid some fields that the person saw and filled, and the value was lost with no
message. A `requiredWhen()` told the number `18` from the text `"18"`. Now, in both
places:

- `Eq`, `Neq`, `In` and `NotIn` compare as text. `Gt`, `Gte`, `Lt` and `Lte` compare
  as numbers, and when one side is not a number the answer is no.
- `true` and `false` go to the page as `true` and `false`. They went as `1` and as
  an empty text, so `visibleWhen('accepts', Eq, true)` never held on the screen.
- An empty field is what the screen keeps for it: an empty text, no entries for a
  list, `false` for a box, and nothing for a number. So `Eq ''` holds for an empty
  text and not for an empty number.
- A text is compared as it was typed, with the spaces around it.

What to check:

- A condition that compares a box with `1` or `'1'`. It holds in neither place;
  write `true`, or use the operator `Truthy`.
- A condition for "the number is empty". Use the operator `Empty`, and not `Eq ''`.
- A `requiredWhen()` that compares a number written as text, or the other way
  around. The field is now required, as the screen already said.
- A comparison of dates with `Gt` or `Lt`. It never holds: use a rule for it, such
  as an `Assert\Callback`.

**A form may ask to erase what the record held in a field that is now hidden.**
Nothing changes until a form asks: a hidden field has no key in `validated()`, so
the record keeps what it had.

What to do, only in a form where the old value must go: override
`clearsHiddenFields()` to return `true`, and empty in the record the fields that
`$form->clearedFields()` names. The value is lost: tell the person on the page
before the form is sent.

**The e-mail and the phone of a person are hidden in the log.** A field whose name
holds `email`, `e-mail`, `phone`, `telefon`, `celular`, `whatsapp`, `msisdn` or
`mobile_number`, or that ends with the word `mobile`, `movil`, `tel`, `cel`, `fone`
or `fax`, is written as `[REDACTED]`, at any depth, and so
is the value beside such a name in a text, as in `email=ana@example.org`. An
address in the middle of a sentence, with no such name, is still written. In a
text, a hidden number that is written in groups, such as a phone or a card, is now
hidden whole, and not only up to the first space.

What to check: who looks in the log for the e-mail of a person finds nothing any
more: write the id of the person, and look for it. A harmless field with such a
name, as `email_sent` or `is_mobile`, is hidden too: give it another name. A name in
another language, or one that does not say what it holds, such as `contact` or
`whats`, is not known, and its value is written. Say it in the first argument of
`DefaultSecretRedactor`.

What to do, when your application keeps a national document: the library knows no
country, so say the name of the field and how the number is written, in
`new DefaultSecretRedactor(['member_card'], ['/\b\d{3}-\d{4}\b/'])`, bound to
`SecretRedactorInterface`. [The standalone guide](docs/standalone.md#9-production)
has the code.

**Production now says in the log what it left out.** A class with `#[When]` or
`#[WhenNot]` that is not for production stays out, as before, and production
starts, as before. What is new is one line, at the level `warning`, with the name
of each such class. It is written when the container is compiled, and not on the
starts that read it from the cache.

What to check: an alert of yours that counts the warnings of the log receives one
more after each publication, when the code has such a class.

**The container on disk is one for each version of the application.** It holds for who
passes the version: the `version` option of `StandaloneApp`, and the new `$version`
of `ContainerFactory`. An update then never starts from the container of the version
before. What to do: pass the version. Without it, clear the cache directory at each
publication, as before. The files of the versions before stay on the disk until
somebody clears it.

**The log says which modules are off, and why.** With no host, the start that
compiles the container writes one line, at the level `warning`, with the name and
the reason of each one. A module that needs another one that is off is named too.

What to do: nothing, or say the reason in the module, with
`whyDisabled(): string`. Do not put a secret or the value of a setting there.

**Every text and every list of a form has a limit: 10,000 characters and 1,000
items.** It holds for a field that says no limit of its own, and it is the same for
a short text, a text area and a rich text. A field that says its own keeps it, also
a larger one. Letters are counted, not bytes. Before, a field with no `max()`
accepted any size.

What to do, **before you update: look for the long texts**, such as a description,
the body of a message, a rich text or data in a hidden field. Where more than
10,000 characters are right, say how many:

- `FieldFactory::textarea('body')->max(100_000)`. `text()`, `email()`, `url()` and
  `hidden()` have `max()` too, and so has a rich text,
  `(new GenericField('body', FieldType::Richtext))->max(100_000)`. The tags of a
  rich text count.
- `FieldFactory::multiselect('students')->maxItems(5000)`, also on an entity picker
  and on tags.
- On a property of a DTO, `#[Assert\Length(max: 100_000)]` or
  `#[Assert\Count(max: 5000)]`.

What to check: a record that already holds a longer text. It stays as it is, and
its form is refused when somebody saves it, until the field says a larger limit.

**A form may refuse a field that it does not have.** Nothing changes until a form
asks: an unknown field is left out in silence.

What to do, only where you want it: override `refusesUnknownFields()` to return
`true`. The error is under the name of the field, with the key
`validation.unknown_field`. The names `id`, `submit`, `cancel` and `save`, and the
ones that begin with an underscore, are of the page and are not counted. If your
host sends its token in the body under another name, send it in a header instead.

**A typed hour is read in the bound time zone everywhere.** Two places used the
zone of the server: a date of a DTO that declares its format, such as
`#[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:i'])]`, and the date of an
address that a controller receives, such as `DateTimeInterface $at`. Both now read
a value without an offset in the zone of `InputTimeZoneProviderInterface`, as forms
already did, and in UTC when nothing is bound. A value with its own offset keeps
it. What is already saved does not change.

What to do: bind the provider when people type hours in your application, and
inside a host use the version of the adapter that binds the zone of the host. To
choose another zone, bind your own class to the interface.

What to check:

- An application with nothing bound, on a server that is not in UTC: these two
  readings change from the zone of the server to UTC.
- The date that a form gives you is still the text that was typed. Read it with
  `IsoDateParser::parseFormInput()`, which uses the same zone, and not with
  `new DateTimeImmutable()`.

**One id follows the request.** Each request gets an id. It is in the answer, as
`X-Request-Id`, in the log, in the messages that the request sends, also while a
worker handles them, and in the calls of the default HTTP client. Each line of the
log also says the version and the environment of the application, and the name of
the event.

The beginning of a line does not change. In the file of a channel, the new data is
one more JSON object at the end: `... INFO: order_created{"orderId":"o-9"} {"requestId":"...",...}`.
In the logger of a standalone application, it is the last field of the context,
`_trace`.

What to do:

- Pass `version: '1.4.0'` to `StandaloneApp::create()`. Without it the line says
  `unknown`.
- An application that builds `LoggerFactory` by hand passes the service
  `Middag\Framework\Logging\LogTrace` as `trace`; autowiring does it by itself.
  Without it, its lines do not change.
- An adapter, or an application with its own logger or HTTP client, wraps them in
  `Middag\Framework\Logging\TraceLogger` and
  `Middag\Framework\Http\Client\RequestIdHttpClient`, and sets the parameters
  `middag.version` and `middag.environment`.

What to check:

- A tool that compares a whole line, or a test that compares the whole context of
  a record: there is one more field.
- Code that asks if the default `HttpClientInterface` is a `GuardedHttpClient`: it
  is now inside a `RequestIdHttpClient`.
- An application that already wrote `X-Request-Id` in the answer: a listener of
  `kernel.response` still wins, and the header that a controller set is replaced.
- The id that arrives with a request is ignored. To keep the one of a system of
  yours beside ours, see [the standalone guide](docs/standalone.md#9-production).

**`BootIsolateFailurePolicy` no longer isolates a module of your application.** It
now says in the log whose the module that failed is, and only the module of a
third party is isolated. With no list of third parties, every module counts as
yours, and a failure stops the start. Before, it isolated every module.

What to do, when you build `new BootIsolateFailurePolicy($logger)`:

- pass the classes of the modules that somebody else wrote:
  `new BootIsolateFailurePolicy($logger, thirdParty: [ShopModule::class])`; or
- keep what you had, and isolate every module:
  `new BootIsolateFailurePolicy($logger, isolateOurs: true)`.

**The policy for a module that fails also decides for `register()`, with no
host.** An application of `StandaloneApp` passes its policy in the new option
`failurePolicy`. With none, a failure stops the start, as before.

What to do, when you build your own `ContainerFactory`: replace your loop that
calls `register()` by `$factory->bootModules($factory->registerModules($modules, $container))`.
Your own loop still works, outside the policy.

What to check: a module that depends on an isolated one is no longer booted.
Before, it was booted without what it needed. A line of the log names the two.

**Five conformance kits ask for more.** Three have a new abstract method, and one
has an abstract method that had a default. The rest is new clauses.

What to do, in a test of yours that extends one of them:

- `TransactionManagerConformanceTestCase`: add `loggedFailures(): int`, the number
  of failures that the log of the last manager was told. Work that fails with no
  transaction open is not thrown either.
- `UserContextResolverConformanceTestCase`: add `supportsImpersonation(): bool`.
  Answer true when a person can act as another one in the host.
- `EntitySourceConformanceTestCase`: add `moreThanTwentyAllowedValues(): ?array`,
  or null when the source never has so many. A source that answers nothing to an
  empty search overrides `searchTerm()`.
- `ConfigResolverConformanceTestCase`: add `createResolverWithTwoSources()`, a
  resolver where two sources hold the key, or null for a host with one source.
- `ConnectionDialectConformanceTestCase`: nothing to add. A `NULL` in a column that
  is `NOT NULL` is not a repeated key.

What to check: `FilesystemConformanceTestCase` runs in one process, so it cannot
see an implementation that checks the path and then renames. Write a test of your
own, with many processes that write to one path.

**The log of a refused access names the route, and not its address.** The seven
lines that the access gate can write have `route` in place of `path`: the name of
the route, or the action where the host names none. The line of an address that no
route answers, or that does not take the method, says the method and no address.

What to do: a reader of the log that looks for `path` in the first ones looks for
`route`. To find an address that does not exist, use the access log of the web
server.

**The detailed log is turned on for one part, for up to one hour.** It turns itself
off. `bin/console middag:log:debug orders --minutes=30` turns on the module
`orders`, and the service `Middag\Framework\Logging\DebugSwitch` does the same from
code. The state is in `cache.app`, so a worker that is running sees it within five
seconds. Without that cache the log goes on, at its normal level.

What changes: a channel of `LoggerFactory` that receives a `DebugSwitch` writes its
`debug` lines only while its module is on. Autowiring gives it one. With
`kernel.debug` on, every part is on. The levels from `info` up do not change.

What to check: an application that leaves the detailed log of a channel on for
days. Raise to `info` the lines that you always want. A `LoggerFactory` that you
build by hand, with no `debug` argument, writes everything, as before. The
`LoggerFactory` that the container has by default is disabled, so a channel writes
nothing until you register yours. The command says so when it is the case.

**New: one step exports or erases the data of a person in every module.** A module
writes one class for each place where it keeps data of a person
(`PersonalDataPlaceInterface`), and `PersonalData` calls all of them and says what
happened in each one. It is optional, and nothing that exists changes. It does not
check who is asking: the caller does, before it. The page `docs/personal-data.md`
has a complete example, and a kit checks a place over its own store.

What to check: a module that is switched off is not reached, and the answer does not
name it.

**A required text with only spaces is refused on a DTO too.** Forms and form
requests already refused it. `#[Assert\NotBlank]` on a property of an object now
reads the text without the spaces around it. The text that you receive is not
changed, and a property named `password`, `currentPassword` or
`passwordConfirmation` is left out.

What to check: a property where spaces alone are a right answer. Give its
constraint a normalizer: `#[Assert\NotBlank(normalizer: 'strval')]`. This holds
for every object that the validator of the container checks, not only for a DTO of
a request.

**A fraction in the address is refused where the action takes an integer.**
`/orders/1.9` with `int $id` answered for the order 1. It is now a 404, as any
value that is not an integer. `1.0` is still 1. A form and a DTO already refused
it.

What to check: a program that writes integers of an address with decimals.

> **IMPORTANT for every application with no host: say the environment.** An
> application of `StandaloneApp` that does not say it no longer starts. Before,
> it was `dev` with `debug: true` and `prod` without.

What to do: pass `environment: 'dev'`, `'test'`, `'staging'` or `'prod'` to
`StandaloneApp::create()`, or set the variable `APP_ENV` (or `MIDDAG_ENV`) of the
process. An empty value counts as not said. Do it in the entry of the web and in
the one of the console.

**With no host, production does not start with `debug: true`.** The details of an
error would be shown to anybody. The debug of Moodle and of WordPress does not
enter here and never stops the plugin.

What to do: pass `debug: false` in production, and `trustedHosts`, which is then
required. A test environment for people to try may use
`environment: 'staging'`, which accepts `debug: true`.

**With no host, a wrong name in `APP_ENV` or `MIDDAG_ENV` stops the start.** Before,
a name that nobody knows, such as `prdo` or `qa`, counted as `prod`.

What to do: write `dev`, `test`, `staging`, `prod` or one of the aliases, or remove
the variable.

**`staging` is no longer production.** `Environment::isProduction()` answers false
when a variable says `staging`, or when WordPress says it in
`wp_get_environment_type()`. The new `Environment::isStaging()` answers true.
`Environment::getEnvironment()` still answers `prod`, so what is loaded does not
change: no route, service or development tool enters or leaves.

What to check: code of yours that asks `isProduction()` and has to run on a staging
site too.

**All the configuration errors of the start are told at once.** With two or more, the
exception is one `InvalidArgumentException`, and its message lists them, one in each
line. With only one, the exception and the text are the same as before. It holds for
the options of `StandaloneApp`, and, on every host, for the services that are missing.

What to check: a script or a test that compares the text or the class of the error. The
first error is the previous exception (`getPrevious()`).

**With no host, a route that cannot work stops the start,** of the pages, of the
commands and of the worker of the queue. The error names each such route.

- **An application that answers today can stop starting.** With the same name twice in
  an address (`/a/{id}/b/{id}`), or a variable of more than 32 letters, the pages that
  are matched before that route answered 200, and only the others answered 500.
- With a static action, or a middleware that does not exist, every page already
  answered 500.

What to do: before you publish, start the application in your CI, as in
`bin/console list`, and correct each route that the message names.

**With no host, an empty option counts as one not given.** `databaseUrl: ''` and
`failureTransport: ''` are read as null, and an empty entry of `trustedHosts` or
`trustedProxies` is left out. An empty `mailerDsn`, or an empty DSN in `transports`, stops
the start.

What to check: a variable that exists and is empty, such as `MAILER_DSN=`. Remove it, or
write `null://null` to send nothing.

**Events that call each other stop at 16, with a warning in the log.** An event
dispatched inside 16 others, one inside another, is not delivered. Whoever
dispatched it receives it back as if nobody listened, the others finish, and
nothing is thrown. Hooks of `HookManager` do the same: `doAction()` returns, and
`applyFilters()` returns the value as it came. Before, a circle ran until the
process died.

What to check:

- the warning `was not delivered` or `did not run` in the log: it names the chain;
- a chain that is not a circle and is deeper than 16, such as a listener that saves
  the children of a record, which save theirs: go through them in one loop;
- code that compares `$container->get('event_dispatcher')` with an injected
  dispatcher, or that asks for `instanceof EventDispatcher`: the interfaces now give
  a view with the limit. The service `event_dispatcher` is still Symfony's class.

**The HTTP client only calls `https://`, in development too.** An `http://`
address is refused with a `TransportException`, on the first request as on a
redirect, and the message names the address to change. It holds for the client
of the framework, for the one of a host built on `GuardedHttpClient`, and for a
service of an internal network. No option brings the old behaviour back. A proxy
that speaks `http` keeps working, because the rule is of the destination.

What to check: the addresses that are configured, such as the one of an
integration, a webhook or an internal service. Change `http://` to `https://`.
A server with a certificate of its own, as a local one, is reached with the
option `cafile`: `HttpClientFactory::create(['cafile' => $file])`.

What to do, if you wrote your own HTTP decorator: the kit
`HttpClientDecoratorConformanceTestCase` now calls `https://` addresses, and has
a clause that an `http://` one is refused and never reaches the inner client.

**A credential does not follow a redirect to another address.** Before, only
`Authorization` and `Cookie` stayed behind, and a key in a header of its own,
such as `X-Api-Key`, went to the address that the other system chose. Now, when a
redirect leaves the scheme, the host or the port of the first address, only the
headers that describe the content follow: `Accept`, `Accept-Encoding`,
`Accept-Language`, `Cache-Control`, `Content-*`, `Range`, `Transfer-Encoding` and
`User-Agent`. The client certificate stays behind too. Within the same address
nothing changes.

What to check: a call that is redirected to another host and needs a header of
yours there, such as the name of a customer. Pass `max_redirects: 0`, read the
`location` header, and call that address with the header it needs.

What to do, if you build `GuardedHttpClient` yourself over a client that has
default headers: give them with `withOptions(['headers' => [...]])` on the guarded
client. It keeps back only the headers that it knows. If you wrote your own
decorator, the kit has the clause `aCredentialDoesNotFollowARedirectToAnotherOrigin`
in place of `authorizationAndCookieDoNotFollowARedirectToAnotherOrigin`.

**For who turns the repetition of a call on, it has three limits.** It is the
`retry` argument of `HttpClientFactory::create()`, and nothing is repeated
without it.

- A request is sent at most 3 times. `$maxRetries` is 2 by default, and was 3; a
  larger number counts as 2.
- A write is repeated only when the request has the header `Idempotency-Key`. A
  write is any method but `GET`, `HEAD`, `OPTIONS` and `TRACE`. Before, a POST was
  sent again after a 429, a 502, a 503 or a refused connection.
- A wait that does not fit in what is left of `max_duration`, or longer than 30
  seconds without it, is not made. The waits before it count. You get the answer
  that arrived, with its `retry-after` header.

What to do: when the other system accepts a key against repetition, send it with
each write: `'headers' => ['Idempotency-Key' => $orderId]`. To repeat a POST after
a 500 or a lost answer too, give the codes to the strategy:
`new GenericRetryStrategy([0, 423, 425, 429, 500, 502, 503, 504])`. A
`RetryableHttpClient` that you build yourself keeps the rules of Symfony.

**Every call to another system has a limit of time and of size.** With nothing
said, it ends after 30 seconds in total, with its redirects and repetitions, and
an answer of more than 10 MB is refused with a `TransportException`. Before, the
only limit was of silence, and an answer had no largest size.

What to check: a call that takes longer, or that brings a file or a large list.
It says its own limits, in the request or in the options of the client:
`['timeout' => 70]` for the silence it accepts, `['max_duration' => 300]` for the
total, and `['extra' => ['max_bytes' => 50 * 1024 * 1024]]` for the size. A call
that already says its `timeout` or its `max_duration` keeps it, and no other limit
of time is put on top.

What to do, if you build `GuardedHttpClient` yourself over a client that has a
default `timeout` above 30 seconds: give it with `withOptions()` on the guarded
client too, which does not see the options of the client it decorates.

**The exception for an internal network names one host.**
`HttpClientFactory::create(allowPrivateNetwork: true)` opened every private
address, the one of a redirect too. That argument does not exist any more, and in
its place there is `internalHost`, with the one host this client may reach there.
Every other private address stays refused.

What to do: write the host where you passed `true`. It is a name or an IP address,
with no scheme, no port and no wildcard. A component that calls two internal
systems builds two clients.

```php
// Before
$client = HttpClientFactory::create(allowPrivateNetwork: true);
// Now
$client = HttpClientFactory::create(internalHost: 'erp.test');
```

**A list that contains itself no longer stops the process that logs it.** The line
shows `[the same list]` where it begins again. What to do: nothing.

**Behind a trusted proxy, the file of the log has the address of who asked.** It had
the one of the proxy (`NullOriginResolver`). It needs `trustedProxies`, and without
it nothing changes. What to do: the address of a person is data of that person, so
check for how long the log is kept.

**The line of the log says who acted.** Its end, the part that already has the id of
the request, gains `actorId`. When a person acts as another one, `actorId` is who
acts and `onBehalfOfId` is the other person. They are ids, never a name: an id
that is an e-mail or has a space is left out. The two are absent where nobody acts
or nobody is known yet. The lines of work that failed in the queue have it too. The
beginning of the line does not change, and still says
`system` in an application with no host. Writing a line never opens a session.
The hiding of secrets does not read the two: they are written as they are.

What to do, in an adapter: nothing, when it binds `UserContextResolverInterface`
and `getImpersonation()` answers. One that throws while a person acts as another
one loses the two ids in those lines.

What to check: how long the log is kept. A line with the id of a person is data of
that person. And what your id is: a login name, or the number of a document, is
written in each line. Answer `getCurrentUserId()` with a number of your own.

**No answer to a write is "nobody knows", and not "it failed".** When a write left
and no status came back, the exception you catch is a `TransportExceptionInterface`
as before, and `UnknownOutcomeException::isCauseOf($failure)` is true. The other
system may have done it. A write that did not arrive is still a failure: a refused
connection, a name that does not resolve, a certificate that is not accepted. So
is a read.

What to check: each place that catches a failure of a write, such as a charge, and
then says "failed" or tries again. Separate this case there: say that it is not
known, and ask the other system before you repeat. The opposite is not a proof: a
write that was answered may fail after it, such as in the page that a redirect names or
in a body that was cut. Repeat only with an `Idempotency-Key`.

```php
use Middag\Framework\Http\Client\UnknownOutcomeException;

try {
    $charge = $client->request('POST', $url, ['json' => $data])->toArray();
} catch (TransportExceptionInterface $failure) {
    if (UnknownOutcomeException::isCauseOf($failure)) {
        // Nobody knows: ask the other system.
    }
}
```

What to do, if you wrote your own HTTP decorator: the kit has a clause for it.
Throw `new UnknownOutcomeException($failure)` when a write may have arrived.

**An e-mail that the server refuses for now leaves no address in the log.** When the
server does not take the message and names nobody as refused for good, the exception
is the same `UnexpectedResponseException`, with the numbers of the answer and without
its text, which repeats the address of the person. What to do: nothing. The whole
conversation is in `getDebug()`, which holds addresses: do not log it.

**An e-mail that is dropped leaves a line in the log.** With no mail server, which is
the DSN `null://null`, each message was dropped in silence. Now each one leaves a
warning, with the id of the message and the number of recipients, and neither an
address nor the subject. With no logger, it goes to the error log of PHP.

What to check: an environment that has no mail server on purpose and sends many
messages. Its log grows by one line for each.

**The sending says who was refused.** When recipients are refused, the exception is
`Middag\Framework\Mail\RefusedRecipientsException`, with three lists: `refused`, `delivered` and `unknown`. Its text has the numbers and no
address. Over one SMTP server, all the ones refused for good are there, and not only the first;
nothing was sent to the others, as before. One that the server only takes later is not
in the list. When the server leaves before it says all, who it was not asked about is in
`unknown`. A transport of a host refuses in the same
way who is not in `acceptedRecipients()`.

What to do, to send to who is left: take the ones of `refused` out of the message and
send it again. Do not write again to who is in `delivered`.

What to do, in an adapter: when the host says which recipients it refused, throw this
exception in `deliver()`. When it only says that the message failed, put everybody in
`unknown`.

What to check: a `catch (TransportException)` of `Symfony\Component\Mailer\Exception`
around the sending. This exception has the interface, `TransportExceptionInterface`, and
not that class: catch the interface. And a test that reads the text `cannot deliver to`.

**With no host, a command called wrong ends with 2.** It is the case of a command, an
option or an argument that does not exist or is missing, and of a value that the
command refuses with the `InvalidArgumentException` of Symfony Console. It was 1, which
stays for a command that fails while it works. On every host,
`middag:recurring:run` ends with 2 for a name that is unknown or not unique.

What to do: a script that reads the exit code learns the 2. It says that calling again
in the same way is of no use.

**An unexpected error reaches the `ErrorReporterInterface` that you bind.** Until now
the library called it nowhere. It is told once, with what looks like a secret hidden:

- a request that was answered with 500 or more, after the answer went out;
- a command that ended with an error, except one that was called in a wrong way;
- a queued work that failed and is not tried again.

The context has one entry, `error`, with `code` (`server_error`, `command_failed` or
`work_failed`), `requestId`, `version` and `environment`. It has no id of a person.
What to check: when your own listener also reports to the tool, each error arrives
twice, so remove yours. What the library sends has no address and no header, but the
tool can add them by itself, such as the full address of the request, with what is in
it, and the headers. Filter them in the configuration of the tool, before you turn it
on (in Sentry, `before_send` and `send_default_pii`). With no reporter bound, nothing changes. With no host, the
start writes a warning when `SentryErrorReporter` is bound and Sentry has no DSN.

**With no host, the console hides what looks like a secret in the error of a command.**
The history of a terminal and the log of a job keep that text. The value of a field
such as `token` or `password`, and the credentials of an address, are `[REDACTED]`;
the rest of the message, and the trace of `-v`, are as before. The rule is the one of
the log, so a `SecretRedactorInterface` of yours holds here too. What to do: nothing.

**With no host and no terminal, a yes or no question receives no.** Before, a command
run by a schedule or by a script took the default of the question, which may be yes. A
text sent through a pipe, such as `yes | bin/console ...`, does not answer either. The
other questions keep their default.

What to do: give the command an option that confirms, such as `--force`, and use it in
the schedule. `messenger:failed:remove` of Symfony asks also with `--force` when it
removes by `--class-filter`: in a schedule, use
`--force` with the ids or with `--all`. A
command that calls another one uses `$this->getApplication()->doRun($input, $output)`,
because `run()` of the other command alone does not follow this rule.

**A command stops the publication of a text with no translation.**
`middag:translations:compare <folder>` compares each language with the reference one,
`en` or the one of `--reference`. It names the texts that are missing, the ones that are
left over and the ones that receive other values, such as `%day%` and `%dia%`, and ends
with 1. An empty text is one that is missing. With no language to compare it ends with
2, so a translation that is lost whole does not pass. The folder has one of three shapes:

- the one of Symfony, `<domain>.<locale>.php`, `json`, `xlf`, `yaml`, `po` or `mo`;
- `languages/` of a plugin of WordPress: `<domain>.pot` and `<domain>-<locale>.po`
  or `.mo`. The values are also the ones of `sprintf()`, such as `%s`, and a text
  with a context (`msgctxt`) is apart from the same text without it;
- `lang/` of a plugin of Moodle: `<locale>/<component>.php`.

What to do: run it in the job that has to pass before a publication. A plugin has no
console, and runs it alone: `vendor/bin/middag-compare-translations lang`. A product
whose texts are in another place gives them to
`Middag\Framework\Translation\CatalogueComparison::between()` in a test.

**A file that somebody sent leaves as a download.** The new
`Middag\Framework\Http\Response\FileResponse` builds the answer over the file that
`FilesystemInterface::open()` gives, in pieces. With `download()` the browser saves it.
With `picture()` a PNG, a JPEG, a GIF or a WebP opens in the page, by its content, and
anything else is a download, a drawing in SVG too. The name cannot write another header,
the browser is told not to guess the type, and no cache keeps the file.

What to do: use it in each route that gives a file of a person, in the place of the
answer that you build. The route still checks who asks. A PDF is always a download.

```php
return FileResponse::download($files->open($path), $row->name);
```

**A form refuses an empty file, and one whose name says another type.** The first has
the error `validation.file.empty`. The second is `validation.file.invalid_type`, in a
field with `accept()`: a picture named `report.pdf` was accepted when the field took
pictures. The kinds are compared, and not the types: a PNG named `photo.jpg` is accepted
where pictures are. The name of a program, such as `.php` or `.exe`, needs the content of
one.

What to do: add the text of `validation.file.empty` to your catalogue. A field with no
`accept()` or no `maxSize()` still has no limit of type or of size: say both.

**Symfony's clock always has the time of the bound clock.** The defaults register
`Symfony\Component\Clock\ClockInterface` as Symfony's `Clock` over the service
`Psr\Clock\ClockInterface`, and no longer as an alias of it. A product may bind a
clock that only has the PSR contract, also after the defaults. Before, that one
reached the queue and ended it with a `TypeError`.

What to do: nothing, in most cases. A clock that you bind to Symfony's contract
is kept. Code that expects the two services to be the same object, such as a test
that reads a `MockClock` by Symfony's contract, reads it by the PSR one.

**An application with no host can send every request to https.**
`new SecurityHeaders(redirectToHttps: true)` answers 301 to a read and 308 to
anything else that came in clear. It is off by default. What to do: nothing.
Behind a proxy that ends TLS, declare it in `trustedProxies` first, or the
redirect repeats.

**The local file store can compare what it wrote.**
`new LocalFilesystem($root, compareAfterWrite: true)` reads each file back and
fails the write when it differs from what was given. It is off by default, and on
since 2.0.0-rc.44. What to do: nothing.

**An application with no host can be stopped for maintenance.**
`StandaloneApp::create()` takes `maintenance:`, off by default. With
`new FileMaintenanceGate('/absolute/path')`, `maintenance:on --reason=...
--until="+30 minutes"` stops it and `maintenance:off` brings it back.
While it stands, **every route answers 503**, with `Retry-After`: if the server
restarts the application when a route fails, check something else during a
maintenance. `messenger:consume` finishes the message it has and takes no other;
one started during the maintenance waits and leaves with 0 when it ends. The
other commands go on. `maintenanceCapability:` names the capability of who still
uses the application, signed in; the login path of the authenticator stays open.
A maintenance past its declared end goes on until it is turned off. What to do:
nothing.

**A failure caught on the Doctrine connection ends the transaction too.** With no
host, a statement that fails on the DBAL connection inside a transaction of the
library ends it, as one that fails through the adapter does, also when the code
catches the exception. Before, the commit kept what was written around it. A
table that does not exist does not count, because the queue creates its own that
way. What to do: do not count on a failed statement, such as a duplicate key, to
go on inside a transaction; look first.

**On PostgreSQL, a commit of Doctrine that would save nothing fails.** After a
statement that failed, `transactional()` and `commit()` of the DBAL connection
answered as if they had saved, and the server had undone everything. They now
throw `TransactionRolledBack`. What to do: nothing.

**A handling that leaves a transaction open fails.** With no host and a database,
what a handler wrote in a transaction that it did not end is undone, the message
fails and the log has an error. A statement that already committed, such as
`CREATE TABLE` on MySQL, cannot be undone, and the log says so. Before, the next messages of the worker wrote
inside it and looked saved. The message then runs again as any other that fails,
up to three times, and each run repeats what the handler does outside the
database: an e-mail or a call to another system goes out once more. What to do:
before you update, look for a handler that begins a transaction and does not end
it. End it, or use `transaction()`.

**A global CORS policy no longer writes over the preflight of a route.** With
`origins: ['*']` in the global policy, the answer to the `OPTIONS` of a route with
`credentials: true` had `*` in place of the site, and the browser refused the site
that the route allows. What to do: nothing.

**`update()` and `delete()` of a query with `limit()` do not reach more than the
limit.** A delete left the limit out, and every matching row went; an update did
the same on PostgreSQL and SQLite when the query had no `orderBy()`. On MySQL and
MariaDB the limit holds, with the `orderBy()` before it. On PostgreSQL and SQLite,
and on Moodle with any database, both calls throw a `LogicException`. `updateOrInsert()` goes on as before. What to
do there: read the ids first and write them with `whereIn()`.

**`login()` starts an empty session for another person,** and after a login that is
over. What a visitor did before signing in stays, and so does what the same person
has while the login holds. What to do: save elsewhere what must survive a change of
person.

### To 2.0.0-rc.40

**A lost delivery counts as a failed attempt.** With `doctrine://`, a message
whose worker stopped, or took longer than `redeliver_timeout`, went to its handler
again with no attempt counted, for ever. Now it is sent again with the retry
delay, and goes to the failure transport when it has no retry left. A worker that
lost its message this way no longer removes it.

What to check: a handler that can take longer than `redeliver_timeout` (one hour
by default). It runs once per attempt, and its message ends in the failure
transport. Raise the option above the longest handler, as in
`doctrine://default?redeliver_timeout=14400`, or run
`messenger:consume --keepalive`. With `max_retries` 0, a worker that stops sends
its message to the failure transport.

**`sync://` is refused as a failure transport in production.** A standalone
application with a queue, such as `doctrine://`, and `sync://` as the place for
its failures no longer starts in `prod`. `sync://` keeps nothing: it ran the
failed message again, and a second failure lost it.

What to do: name a transport that keeps the message, such as
`'failed' => 'doctrine://default?queue_name=failed'`.

### To 2.0.0-rc.39

**More names are hidden in the log, and less harmless text.** The keys
`sesskey`, `PHPSESSID`, `MoodleSession`, `sid`, `session`, `session_key`, `hmac` and `sign` are in
the default list, as a field, in a text and in the address of a request.

What to check: a tool that reads these lines.

- `sid` and `hmac` are found as a whole word, and `session` and `sign` as the
  last word of a name: `user_session` is hidden, and `session_count`, `signed_at`
  and `design` are not. A field `session` with the name of a class is
  `[REDACTED]`, and so is an identifier such as `AccountSid`.
- In a text, `session` and `sign` before a colon and one short word of letters
  stay readable: `Session: morning`. With any other value or sign they are
  hidden: `session: 5f2a9c`, `session=abc`.
- `author`, `authenticated`, `token_type` and the number of a counter such as
  `max_tokens` are readable again, as a field and in a text. To hide one of
  them, pass it in `$additionalKeys` of `DefaultSecretRedactor`.

### To 2.0.0-rc.38

**The log hides more.** The logger of a channel (`LoggerFactory`) and the one of
the composition now read the same places: the keys of the context, the text of
the message and the text of each field. The keys `session_id`, `signature` and
`sig` are in the default list, in any spelling.

What to check: a tool that reads these lines.

- The text of a field is read as a message is, and a name is found by a part of
  it, so harmless text can lose a value: `Invalid token: expired` becomes
  `Invalid token: [REDACTED]`.
- A field with a harmless value under one of those names, such as the number of
  a session in `session_id`, is now `[REDACTED]`.
- A text of more than 32 KB in a field is cut there and ends with `[cut]`, and so
  is the message of the logger of a channel. The logger of the composition
  already cut its message.
- A quoted value keeps its quotes: `"api_key":"[REDACTED]"`, and not
  `"api_key":[REDACTED]`.

### To 2.0.0-rc.37

**A caught failure ends the transaction.** Inside
`ConnectionAdapterInterface::transaction()` of `PdoConnectionAdapter` and of
the standalone composition, the first statement that fails ends the
transaction, also when your code catches the exception. No other statement
runs, nothing is saved, and `transaction()` throws that first failure. Before,
on MySQL and SQLite, the rest of the work could be saved.

What to do: look for a `try` around a statement inside `transaction()`.

- A repeated key that may happen is not a failure: write the statement so that
  it accepts it, with `SqlDialectInterface::upsertClause()`, or read before.
- In the standalone composition, put what may fail in a `transaction()` of its
  own inside the first one. It is undone alone, and the outer one goes on. This
  ended in 2.0.0-rc.41: put it before or after the first one.
- Otherwise, catch the exception outside `transaction()`.

**MySQL and MariaDB: a change of table is refused inside `transaction()`.**
`CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME`, `GRANT`, `REVOKE`, `LOCK
TABLES`, `ANALYZE`, `OPTIMIZE`, `FLUSH` and the like commit what came before
them, so the transaction was already broken there. Now they throw `MiddagPersistenceException` before they run. `CREATE
TEMPORARY TABLE` and `DROP TEMPORARY TABLE` are accepted.

What to do: change the tables before or after the transaction. The migration
runners open no transaction and need no change.

**A transaction is opened and closed by `transaction()` alone.** In every
database, `BEGIN`, `START TRANSACTION`, `COMMIT` and `ROLLBACK` are refused as
statements inside it; the ones of a savepoint are accepted. In the standalone
composition, a transaction that your code began on the DBAL connection and did
not close makes `transaction()` throw with nothing saved. Before, it returned
as if it had saved.

What to do: look for these four statements in what you send to the database, and
put the work inside `transaction()`. Remove a `beginTransaction()` of your own
around it, or close it before.

**An adapter of your own** has one more clause to pass in
`ConnectionDialectConformanceTestCase`:
`transactionNeverReportsAsSavedWhatAFailedStatementUndid`. After a failed
statement that the work caught, either the rest is saved, or `transaction()`
throws and nothing is.

## From 2.0.0

Each MAJOR release after `2.0.0` adds an entry here: what changed in the
`@api` surface and what a consumer does about it, with the old and the new
symbol. A change that can be deprecated first is announced in a MINOR, as
[`API-STABILITY.md`](API-STABILITY.md) states.

No entries yet.

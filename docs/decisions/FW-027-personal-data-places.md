---
title: 'Personal data: each module declares its places, and one step exports or erases in all of them'
status: accepted
date: 2026-12-28
last-updated: 2026-12-30
lang: en
domains: [framework, kernel, adapters]
deciders: [leadership]
decision: 'A module that keeps data of a person writes one class for each place where it does; one service exports or erases a person in every place, names every place in its answer, and logs only names, numbers and classes of failure.'
related: [FW-012, FW-020, FW-022, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [middag-php-framework:docs/personal-data.md]
---

# FW-027: Personal data: each module declares its places, and one step exports or erases in all of them

## Context

A person may ask for a copy of what an application has about them, or ask to be erased. The data is in the tables, the files and the queue of many modules. Without a common way, each application writes its own list by hand, a table that is missing from the list is never erased, and nobody is told. What failed halfway is forgotten in the same silence.

Moodle and WordPress each have a privacy tool of their own, with a contract of their own, and a module that runs on both would write the same thing twice.

## Decision

### The contract is optional, and is one class for each place

`Privacy\Contract\PersonalDataPlaceInterface` has `name()`, `export($person)` and `erase($person)`. `ModuleInterface` does not change, and a module that keeps no data of a person declares nothing.

- `name()` is static, so the container compiles the list of names without building a place. Two places with one name, and a name that is not a code, fail the compile.
- `export()` gives one item at a time, in an order that does not change, so a large export does not fill the memory and a host can ask for it by pages.
- `erase()` answers with a `PlaceErasure`: how many things were erased, made anonymous or kept. What is kept has a reason, which is a case of an enum of the module with a code as its value. The framework declares no reason for the places of a module. It also says how many things of others no longer point to the person, and how many are gone by themselves, within how many days (amendment of 2026-12-29). To detach is work done; what is kept or ends by itself is in the answer each time.
- `$person` is only the identifier. The order of the places is not promised, so a place never depends on what another one holds.

The places are collected as the hook registers are (FW-012, FW-022): autoconfiguration adds the tag `middag.personal_data_place`, and a compiler pass builds a locator.

### One service calls all of them

`Privacy\PersonalData` is a host entry.

- **A failure does not stop the others.** The answer is complete only when every place did its part, and a place that failed is in it by name.
- **Repeating is safe.** To erase what is already gone answers that there was nothing to erase. That is how an incomplete request is completed.
- **Nothing of the person goes to the log.** A line has the name of the place, the numbers of the result and, for a failure, the class of the exception. The text of an exception may hold data, so it goes neither to the log nor to the exception that the caller receives.
- **It does not decide who may ask.** The caller checks the permission first (FW-020). An erasure cannot be undone.

### In a host, the tool of the host is in command

An adapter lists the places and exports or erases one at a time, through the same service. It adds no second way.

### The framework declares one place: the stored messages

Amendment of 2026-12-30. Before it, the framework declared no place. A message that failed is kept until somebody acts, with everything it carries, and an application that did not think of it answered "complete" with the data still there.

`Privacy\StoredMessagesPlace` (`middag.messages`) reads the messages of a store. The rules are here once, and each store only gives its messages, in pages (`Privacy\Contract\StoredMessagesInterface`): the framework has the one of the `doctrine://` transports, and an adapter has the one of its host.

- **The message says whose it is**, by the optional `Privacy\Contract\PersonalMessageInterface`: `personId()` and `fieldsLeftOut()`. The `UserContextStamp` says who sent it, and that is another thing.
- **A message of the person** leaves with its fields. When it failed, or ran and the queue of a host still has its copy (`done`), an erasure removes it.
- **A message that the person only sent**, or that somebody sent while acting as them or they sent while acting as another, leaves with its name and its time, and nothing of what it carries. An erasure keeps it (`only_sent`), because it is the work, and may be the data, of somebody else.
- **A message that will still run (`queued`) or is being repeated now (`retrying`)** is kept: removed in the middle, it could come back when it fails again. When it works it is gone by itself, and when it fails a new request erases it.
- **A field with the name of a secret, and what looks like one inside a text, are hidden.** The redactor of the log reads the fields. The field stays in the copy, with its value hidden. That redactor hides an e-mail and a phone too, since the message may name another person.
- **The text of the failure never leaves**, for the same reason.

The other tables of the framework hold data of a person only through the application. `docs/personal-data.md` lists them, so that an application knows.

- **The queue is read before the failures.** A message that fails for good meanwhile is found twice, and never in neither.
- **The reading can stop and go on.** Only the message says whose it is, so all of them are read, and the privacy tool of a host may run inside a web request. `ResumablePlaceInterface` gives a place in parts, and `PersonalData::exportPart()` and `erasePart()` do it for every place.

Left out: the messages of Redis, of AMQP and of any store that cannot be read without taking the message from its worker; a message that cannot be opened, or that does not say whose it is and was sent by somebody else. The log says how many could not be opened.

## Considered options

- **A method on `ModuleInterface`.** Refused: every module would have to answer, also the ones with nothing to declare, and every existing module would break.
- **A list of tables and columns, as data.** Refused: a folder of files and a queue do not fit in it, and neither does "keep the ones that have an invoice".
- **A reason to keep as a text.** Refused: a text may name the person, and cannot be translated or counted.

- **To erase also what the person only sent** (amendment of 2026-12-30). Refused: the work of another person would be lost, and the one who sent it is not whose data it is.
- **To read the queue by `ListableReceiverInterface`.** Refused: it loads everything, leaves out a message that waits for its time, and in a host it takes the rows it reads.

## Deliberate exceptions

- **A module that is switched off is not reached.** It still has its data, but it has no service in the container (FW-025), and the framework does not build one for it. The documentation says so, and how an application keeps such a place reachable.
- **The original exception is not the previous one of `PlaceFailedException`.** The hierarchy of FW-010 keeps it for who investigates; here its text could carry data of the person to a log.

## Symfony/Laravel reference

Neither has an equivalent. The collection of the services follows Symfony's tagged services and service locators.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Every place is called, a failure stops nobody and is named, and calling again completes the request | `tests/Privacy/PersonalDataTest` | coded |
| The log and the exception have nothing of the person | `tests/Privacy/PersonalDataTest` (`theLogHasThePlaceAndTheResultAndNothingOfThePerson`, `theFailureOfOnePlaceNamesItAndItsClassOnly`) | coded |
| What is detached is work done; what ends by itself is said with the days, the same each time | `tests/Privacy/PlaceErasureTest`, `tests/Conformance/PersonalDataPlaceThatEndsByItselfTest` | coded |
| A reason to keep is a code | `tests/Privacy/PlaceErasureTest` | coded |
| Places are found by the contract or the tag; two with one name fail the compile | `tests/Privacy/PersonalDataPassTest` | coded |
| The places of the application and of its enabled modules answer, also from the dumped container; the one of a module that is switched off does not | `tests/Runtime/StandalonePersonalDataTest` | coded |
| The kit of a place, over a table that erases, a table that keeps and a folder of files | `tests/Conformance/PersonalDataPlaceDefaultsTest`, `tests/Conformance/PersonalDataPlaceThatKeepsTest`, `tests/Conformance/PersonalDataPlaceOfFilesTest` | coded |
| The stored messages: whose each one is, what leaves in the copy, what is erased and what is kept | `tests/Privacy/StoredMessagesPlaceTest`, and the kit in `tests/Conformance/PersonalDataPlaceOfMessagesTest` and `tests/Conformance/PersonalDataPlaceOfSentMessagesTest` | coded |
| The same over MySQL, MariaDB and PostgreSQL | `tests/Database/Matrix/StoredMessagesMatrixTest` | coded |

## Consumer impact

- **middag-io/moodle and middag-io/wordpress:** each connects the places to the privacy tool of its host, place by place. Their present privacy contracts keep working until then.
- **Demo and boilerplates:** a module that keeps data of a person declares its places. One that does not changes nothing.

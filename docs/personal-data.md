# Data of a person

Who uses an application may ask for a copy of what it has about them, or ask to be erased. That data is in many places, and each module knows only its own. So each module says where it keeps data of a person, and one step exports or erases in all of them (FW-027).

- A module writes one class for each place: a table, a folder of files, the queue. A module that keeps no data of a person writes none.
- `Middag\Framework\Privacy\PersonalData` calls all the places and answers what happened in each one.

> **The framework does not check who is asking.** Check the permission before you call it, and check that the request is really of that person. **An erasure cannot be undone.**

## A place

The example is a shop. An order with an invoice has to stay, because of a law. The others go away.

The reasons to keep something are an enum of the module. Its values are codes, and the text that a person reads is of the application. The framework suggests no reason: whether a law or an agreement asks for it is for who answers for the product.

```php
enum OrderKept: string
{
    case TaxLaw = 'tax_law';
}
```

```php
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

final class OrderPlace implements PersonalDataPlaceInterface
{
    public static function name(): string
    {
        return 'shop.orders';
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->ordersOf($person)->lazy() as $order) {
            yield [
                'product' => $order->getAttribute('product'),
                'address' => $order->getAttribute('address'),
                'invoice' => $order->getAttribute('invoice'),
            ];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        $erased = $this->ordersOf($person)->whereNull('invoice')->delete();

        return PlaceErasure::of(erased: $erased)
            ->withKept(OrderKept::TaxLaw, $this->ordersOf($person)->count());
    }

    /**
     * @return ModelQuery<Order>
     */
    private function ordersOf(int|string $person): ModelQuery
    {
        return Order::query()->withoutGlobalScopes()->where('person_id', $person);
    }
}
```

There is nothing to register: a service that implements the contract is found by itself. A service with no autoconfiguration takes the tag `middag.personal_data_place` (`PersonalData::PLACE_TAG`).

What a place follows:

| Method | Rule |
|---|---|
| `name()` | A code that does not change, such as `shop.orders`. Two places with the same name, or a name that is not a code, fail when the container compiles. |
| `export()` | Only this person, one item at a time with `yield`, so a large export does not fill the memory. A field is a text, a number, true or false, null, an array of these, or an `OpenFileInterface` for the content of a file. The items come in the same order each time. |
| `erase()` | It may be called again. When nothing is left it answers `PlaceErasure::nothing()`, and never fails. |

`$person` is the identifier of the account, never an e-mail or a name. A place looks in every customer of the application, which is why the example leaves the global scopes out. It finds its data by the identifier alone, because the order of the places is not promised.

What `erase()` answers, in numbers and never with a value:

| What happened | The answer |
|---|---|
| The row or the file is gone | `PlaceErasure::of(erased: 3)` |
| The row stays and no longer leads to the person: the fields that say who it is are empty, or it points to nobody | `PlaceErasure::of(anonymized: 2)` |
| Something of others stays and no longer points to the person, such as a course whose teacher was erased | `PlaceErasure::of(detached: 1)` |
| It stays with the person in it, for a reason | `->withKept(OrderKept::TaxLaw, 1)` |
| It stays with the person in it, and is gone by itself within some days, such as a delivery that you clear each week | `->withExpiring(days: 7, count: 1)` |

The days are the whole period, and not what is left of it: called again, the place gives the same answer. The framework clears nothing by itself, so the period has to be true in your application.

## The call

```php
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Privacy\PersonalData;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class ErasePersonController
{
    #[Route('/people/{id}/erase', name: 'people_erase', methods: ['POST'])]
    #[Auth(capabilities: ['people.erase'])]
    public function __invoke(int $id, PersonalData $data): JsonResponse
    {
        $result = $data->erase($id);

        return new JsonResponse($result, $result->isComplete() ? 200 : 500);
    }
}
```

The answer names every place:

```json
{
    "places": {
        "shop.orders": {"erased": 2, "anonymized": 0, "kept": {"tax_law": 1}, "detached": 0, "expiring": []}
    },
    "failed": ["shop.photos"]
}
```

- **A place that fails does not stop the others.** It is in `failed`, and `isComplete()` is false.
- **To complete it, call `erase()` again.** The places that are done answer that there is nothing to erase. What is kept and what ends by itself are in the answer each time.
- Do not call it inside a transaction: one place that fails would undo the others.
- An empty identifier, and 0, are refused before any place is called.

The export gives each item to a function, which writes it where you want:

```php
$result = $data->export($id, function (string $place, array $item) use ($file): void {
    fwrite($file, json_encode(['place' => $place, 'item' => $item], JSON_THROW_ON_ERROR) . "\n");
});
```

A place that has files gives an `OpenFileInterface` in a field: read it with `pieces()` and close it before you write the item. When `isComplete()` is false, say so to who asked for the copy. Items that a place gave before it failed were already delivered.

**The log** has the name of each place, the numbers of its result and, for a failure, the class of the exception. It never has the person, a value or the text of the exception, because that text may hold data of the person. What your own code logs inside a place is yours to check.

## What the answer does not cover

- **A module that is switched off still has its data, and is not reached.** Its classes are not services of the container, so its places are not called and the answer does not name them: "complete" says nothing about them. Switch the module on for the erasure, or keep the class of the place outside the namespace of the module, in the `src/` of the application, where it is found while the module is off. Such a place uses nothing that the module registers.
- **A table that no place declares** is not in the answer either. With no place at all, the answer is complete and empty.
- **Who was erased may come back** from a late notice or a restored copy of the database. The framework keeps no list of who was erased.

## The messages that failed

A message that failed stays in the queue until somebody repeats or removes it, with everything it carries. The framework declares the place of the `doctrine://` transports by itself, with the name `middag.messages`. In Moodle and in WordPress the adapter declares its own.

Say in the message whose data it has:

```php
use Middag\Framework\Privacy\Contract\PersonalMessageInterface;

final readonly class SendGrade implements PersonalMessageInterface
{
    public function __construct(private int $studentId, private string $grade, private string $noteOfTheTeacher) {}

    public function personId(): int
    {
        return $this->studentId;
    }

    public function fieldsLeftOut(): array
    {
        return ['note'];
    }

    public function toPayload(): array
    {
        return ['student' => $this->studentId, 'grade' => $this->grade, 'note' => $this->noteOfTheTeacher];
    }

    public static function fromPayload(array $payload): static
    {
        return new self($payload['student'], $payload['grade'], $payload['note']);
    }
}
```

| The message | In the copy | In an erasure |
|---|---|---|
| Is of the person, and failed | Its name, the time, and its fields | Erased. It can no longer be repeated |
| Is of the person, and already ran, in a host queue that keeps a copy of it (`done`) | Its name, the time, and its fields | Erased |
| Is of the person, and will still run | The same, with `kept_after_erasure: queued` | Kept (`queued`) |
| Is of the person, and a worker is repeating it now | The same, with `kept_after_erasure: retrying` | Kept (`retrying`) |
| Was only sent by the person, also while acting as somebody else or while somebody acted as them | Its name and the time, with `kept_after_erasure: only_sent`, and nothing of what it carries | Kept (`only_sent`) |

- **`queued` and `retrying` end by themselves when the message works.** When it fails, ask for the erasure again. `messenger:failed:retry` does not mark the message that it repeats, so one that is repeated by hand during the erasure may come back if it fails: do not do both at once.
- **The value of a secret is hidden, and the field is still in the copy** as `[REDACTED]`: a field that the log hides by its name (`SecretRedactorInterface`), one of `fieldsLeftOut()`, and what looks like a secret inside a text, such as what follows the `?` of an address. The log hides an e-mail and a phone too, so they are hidden here.
- **Declare in `fieldsLeftOut()` what is about another person**, or is sensitive and has a common name. Nobody else can tell. The names are the ones of the first level of `toPayload()`, as they are written there.
- Limits of what is hidden: an e-mail or a phone inside a text, or in a list, leaves as it is, because only the name of the field tells it. The key of a map leaves as it is too. Keep these out of a message, or put the field in `fieldsLeftOut()`.
- When the fields of one message cannot be read, such as a number that is not finite, only that item goes without them, with `fields_not_read: true`. An erasure still removes it.
- A message with no `PersonalMessageInterface` is reached only by who sent it. **One that cannot be opened is not reached**: nobody can tell whose it is. The log says how many there are, and in a request that runs in parts it has one line for each part that found some.
- **A message that fails while the request runs may be there twice**: as `queued`, and then among the failures. It is never left out.
- **All the messages are read to find the ones of one person**, because only the message says whose it is. With 262,000 rows, one person took 45 seconds, with 14 MiB of memory. Keep the failures short, and run a request over a long queue outside a web request, or in parts (`PersonalData::exportPart()` and `erasePart()`).
- **The messages of Redis, of AMQP and of any other transport are not reached.** Declare a place for them, or give them a period.
- A place of yours over the same messages takes the name `middag.messages`, and then the one of the framework is not used.

## The places of the framework

Besides the stored messages, the framework keeps data of a person only through your application, and declares no place. If your application uses one of these, it is the one to declare it or to give it a period:

| Where | What it may have |
|---|---|
| The messages of a transport other than `doctrine://`, with the ones that failed | What your messages carry. A message that carries only ids has little to erase |
| The sessions (`session.save_path`, or your own handler) | What your application puts in the session. It ends by its own lifetime |
| The generation of the sessions (`_middag_session_generations`) | A hash of the identifier and a number. Do not erase the row: a session that was ended could be valid again |
| The cache | What your application stores in it, until its lifetime ends |
| The counters of the rate limiter | The network address of who made the requests, for a short time |
| The log files | The actor that your `ActorResolverInterface` gives, and what your application writes |

## Proving a place

`Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase` checks your class over your own store: the export brings only that person, erasing twice is safe, and erasing one person leaves the others.

```php
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;

final class OrderPlaceTest extends PersonalDataPlaceConformanceTestCase
{
    protected function setUp(): void
    {
        // Create the table, and three people when it needs them.
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return new OrderPlace();
    }

    protected function person(): int
    {
        return 7;
    }

    protected function anotherPerson(): int
    {
        return 8;
    }

    protected function personWithNoData(): int
    {
        return 9;
    }

    protected function store(int|string $person): string
    {
        $product = 'product ' . bin2hex(random_bytes(6));
        Order::create(['person_id' => $person, 'product' => $product, 'address' => 'Street 1']);

        return $product;
    }
}
```

Write a second class with a `store()` that creates what the place keeps, here an order with an invoice, and one more for what ends by itself.

## Inside Moodle and WordPress

The privacy tool of the host is the only way in: it receives the request, checks who asks and calls the places through the adapter. Do not write a second screen or route for it there. What the adapter does is in [Writing a host adapter](host-adapter.md#personal-data).

<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FormErrorBags;
use Middag\Ui\Form\FormErrors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Validation errors survive one redirect, with and without a bag name, and are
 * deleted on read. They are one serialized envelope in one session attribute.
 *
 * @internal
 */
#[CoversClass(FlashedErrors::class)]
final class FlashedErrorsTest extends TestCase
{
    #[Test]
    public function errorsSurviveOneRedirectAsAFlatMap(): void
    {
        $session = $this->session();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required']));

        $errors = (new FlashedErrors($session))->pull();

        $this->assertInstanceOf(FormErrors::class, $errors);
        $this->assertSame('{"title":"Required"}', json_encode($errors, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function errorsUnderABagComeBackAsThatBag(): void
    {
        $session = $this->session();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required']), 'createTask');

        $errors = (new FlashedErrors($session))->pull();

        $this->assertInstanceOf(FormErrorBags::class, $errors);
        $this->assertSame('{"createTask":{"title":"Required"}}', json_encode($errors, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function anEmptyBagNameIsTheFlatMap(): void
    {
        $session = $this->session();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required']), '');

        $this->assertInstanceOf(FormErrors::class, (new FlashedErrors($session))->pull());
    }

    #[Test]
    public function theyAreDeletedOnRead(): void
    {
        $session = $this->session();
        $flashed = new FlashedErrors($session);
        $flashed->flash(new FormErrors(['title' => 'Required']), 'bag');

        $flashed->pull();

        $second = $flashed->pull();

        $this->assertFalse($session->has(FlashedErrors::DEFAULT_KEY));
        $this->assertInstanceOf(FormErrors::class, $second);
        $this->assertSame('{}', json_encode($second, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aBagNameNeverOutlivesItsErrors(): void
    {
        $session = $this->session();
        $flashed = new FlashedErrors($session);
        $flashed->flash(new FormErrors(['title' => 'Required']), 'bag');
        $flashed->pull();
        $flashed->flash(new FormErrors(['name' => 'Required']));

        $this->assertInstanceOf(FormErrors::class, $flashed->pull());
    }

    #[Test]
    public function theSessionHoldsOnlySerializedData(): void
    {
        $session = $this->session();
        (new FlashedErrors($session))->flash(new FormErrors([
            'email' => new FieldMessage('Invalid email', 'validation.email', 'validators', ['format' => 'email']),
        ]));

        $stored = $session->get(FlashedErrors::DEFAULT_KEY);

        $this->assertIsArray($stored);
        $this->assertSame(['bag', 'errors'], array_keys($stored));
        $this->assertIsArray($stored['errors']);
        $this->assertSame($stored, json_decode(json_encode($stored, \JSON_THROW_ON_ERROR), true), 'no object in the session');
        $this->assertSame(
            '{"email":{"message":"Invalid email","key":"validation.email","domain":"validators","params":{"format":"email"}}}',
            json_encode((new FlashedErrors($session))->pull(), \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function aValueThatIsNotAnEnvelopeReadsAsEmpty(): void
    {
        $session = $this->session();
        $session->set(FlashedErrors::DEFAULT_KEY, 'junk');

        $errors = (new FlashedErrors($session))->pull();

        $this->assertInstanceOf(FormErrors::class, $errors);
        $this->assertSame('{}', json_encode($errors, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theKeyIsConfigurable(): void
    {
        $session = $this->session();
        (new FlashedErrors($session, 'component_errors'))->flash(new FormErrors(['a' => 'b']));

        $this->assertTrue($session->has('component_errors'));
        $this->assertFalse($session->has(FlashedErrors::DEFAULT_KEY));
        $this->assertSame('{"a":"b"}', json_encode((new FlashedErrors($session, 'component_errors'))->pull(), \JSON_THROW_ON_ERROR));
    }

    private function session(): Session
    {
        return new Session(new MockArraySessionStorage());
    }
}

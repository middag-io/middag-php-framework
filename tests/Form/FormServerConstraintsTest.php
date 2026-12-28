<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FileValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/**
 * The server-side constraint of each field method, one test per row: readonly,
 * file maxSize, file accept, date min, date max, date step, number min, number
 * max and number step. Each row proves the value that is allowed and the value
 * that is refused, as a {@see FieldMessage}.
 *
 * Date min, max and step exist on the server only: the ui wire has no key for
 * them, so the last test checks nothing about them is emitted.
 *
 * @internal
 */
#[CoversClass(FormValidator::class)]
#[CoversClass(ServerConstraints::class)]
#[CoversClass(AbstractForm::class)]
final class FormServerConstraintsTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    // --- readonly ---------------------------------------------------------

    #[Test]
    public function readonlyDiscardsThePostedValue(): void
    {
        $form = new class(new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()))) extends AbstractForm {
            public function schema(): array
            {
                return [
                    FieldFactory::text('code')->readonly()->default('LOCKED'),
                    FieldFactory::text('title'),
                ];
            }
        };

        $form->hydrate(['code' => 'HACKED', 'title' => 'ok']);
        $form->validate();

        self::assertSame(['title' => 'ok'], $form->validated());
        self::assertArrayNotHasKey('code', $form->state()->values());
        self::assertTrue($form->isSubmittedAndValid());
    }

    #[Test]
    public function aReadonlyRequiredFieldIsNotValidatedAndNeverBlocksTheForm(): void
    {
        $errors = $this->validate(FieldFactory::text('code')->required()->readonly(), ['code' => 'posted anyway']);

        self::assertSame([], $errors);
        self::assertSame([], $this->validate(FieldFactory::text('code')->required()->readonly(), []));
    }

    // --- file -------------------------------------------------------------

    #[Test]
    public function fileMaxSizeRefusesALargerUpload(): void
    {
        $field = FieldFactory::file('doc')->maxSize(10);

        self::assertSame([], $this->validate($field, ['doc' => $this->upload(10, 'a.txt')]));

        $error = $this->validate($field, ['doc' => $this->upload(11, 'a.txt')])['doc'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.file.too_large', $error->key);
        self::assertSame(10, $this->limit($error));
    }

    #[Test]
    public function fileMaxSizeMeasuresTheFileNotTheDeclaredSize(): void
    {
        $field = FieldFactory::file('doc')->maxSize(10);

        self::assertSame([], $this->validate($field, ['doc' => new FileValue('/f/a', 'a.txt', 5)]));
        self::assertArrayHasKey('doc', $this->validate($field, ['doc' => new FileValue('/f/a', 'a.txt', 11)]));
        // A value whose size cannot be read is refused while a limit is set.
        self::assertArrayHasKey('doc', $this->validate($field, ['doc' => new FileValue('/f/a', 'a.txt')]));
    }

    #[Test]
    public function fileAcceptRefusesAnotherType(): void
    {
        $field = FieldFactory::file('doc')->accept(['image/*', '.pdf', 'text/csv']);

        self::assertSame([], $this->validate($field, ['doc' => new FileValue('/f/a', 'p.png', 1, 'image/png')]));
        self::assertSame([], $this->validate($field, ['doc' => new FileValue('/f/a', 'Report.PDF', 1)]));
        self::assertSame([], $this->validate($field, ['doc' => new FileValue('/f/a', 'x', 1, 'text/csv; charset=utf-8')]));

        $error = $this->validate($field, ['doc' => new FileValue('/f/a', 'run.exe', 1, 'application/x-msdownload')])['doc'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.file.invalid_type', $error->key);
    }

    #[Test]
    public function fileAcceptReadsTheTypeOfARealUploadFromItsContent(): void
    {
        $field = FieldFactory::file('doc')->accept(['text/plain']);

        // The client says text/plain; the content is not.
        // A complete 1x1 PNG: its signature, IHDR, IDAT and IEND are recognised by every libmagic.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==', true);
        self::assertIsString($png);
        $binary = $this->tempFile($png);
        $liar = new UploadedFile($binary, 'notes.txt', 'text/plain', null, true);

        self::assertArrayHasKey('doc', $this->validate($field, ['doc' => $liar]));
        self::assertSame([], $this->validate($field, ['doc' => $this->upload(5, 'notes.txt')]));
    }

    #[Test]
    public function anExtensionTokenMustHoldAgainstTheDetectedType(): void
    {
        $field = FieldFactory::file('doc')->accept(['.pdf']);
        $php = new UploadedFile($this->tempFile('<?php system($_GET["c"]); ?>'), 'x.pdf', 'application/pdf', null, true);
        $pdf = new UploadedFile($this->tempFile("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"), 'x.pdf', null, null, true);

        $error = $this->validate($field, ['doc' => $php])['doc'] ?? null;
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.file.invalid_type', $error->key);
        self::assertSame([], $this->validate($field, ['doc' => $pdf]));
        // The name alone is still not enough for a real file named otherwise.
        self::assertArrayHasKey('doc', $this->validate($field, ['doc' => new UploadedFile($pdf->getPathname(), 'x.txt', null, null, true)]));
    }

    #[Test]
    public function anEmptyFileIsRefusedInEveryField(): void
    {
        foreach ([FieldFactory::file('doc'), FieldFactory::file('doc')->maxSize(10)->accept(['.txt'])] as $field) {
            self::assertSame('validation.file.empty', $this->validate($field, ['doc' => $this->upload(0, 'a.txt')])['doc']->key);
        }

        self::assertArrayHasKey('doc', $this->validate(FieldFactory::file('doc'), ['doc' => new FileValue('/f/a', 'a.txt', 0)]));
    }

    #[Test]
    public function aNameThatSaysAnotherTypeIsRefused(): void
    {
        $gif = 'GIF89a' . "\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff" . ',' . "\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
        $field = FieldFactory::file('doc')->accept(['image/*', 'application/pdf', 'text/plain', 'text/csv']);
        $send = fn (string $content, string $name): array => $this->validate($field, ['doc' => new UploadedFile($this->tempFile($content), $name, null, null, true)]);

        self::assertSame('validation.file.invalid_type', $send($gif, 'report.pdf')['doc']->key);
        self::assertSame([], $send($gif, 'face.gif'));
        self::assertSame([], $send($gif, 'face'), 'a name that says no type');
        self::assertSame([], $send($gif, 'face.of-ana'), 'a name that says a type nobody knows');
        self::assertSame([], $send("id;name\n1;Ana\n", 'people.csv'), 'a CSV is read as plain text');
        self::assertArrayHasKey('doc', $send('<html><script>steal()</script></html>', 'face.gif'));
        self::assertSame([], $this->validate(FieldFactory::file('doc'), ['doc' => new UploadedFile($this->tempFile($gif), 'report.pdf', null, null, true)]), 'a field that says no type checks none');
    }

    /**
     * One format has several names, and the content says another one of them.
     */
    #[Test]
    #[DataProvider('filesOfTheirKind')]
    public function aFileWhoseContentIsOfTheKindOfItsNameIsAccepted(string $content, string $name, string $accept, bool $accepted): void
    {
        $file = new UploadedFile($this->tempFile((string) hex2bin($content)), $name, null, null, true);

        self::assertSame($accepted, $this->validate(FieldFactory::file('doc')->accept([$accept]), ['doc' => $file]) === [], (string) $file->getMimeType());
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function filesOfTheirKind(): iterable
    {
        $tiff = '49492a0008000000000000000000';
        $mp4 = '00000018667479706d703432000000006d70343269736f6d';
        $pdf = bin2hex("%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n");
        $zip = '504b03041400' . str_repeat('00', 40);

        yield 'a raw photo' => [$tiff, 'photo.nef', 'image/*', true];

        yield 'a sound in the container of a video' => [$mp4, 'voice.m4a', 'video/mp4', true];

        yield 'a drawing saved as PDF' => [$pdf, 'logo.ai', 'application/pdf', true];

        yield 'a picture that the server cannot read' => ['0001020300ff', 'photo.heic', 'application/octet-stream', true];

        foreach (['qt  ' => 'video/*', '3gp4' => 'video/*', 'M4A ' => 'audio/*'] as $brand => $accept) {
            yield 'an MP4 of the brand ' . $brand => ['0000001866747970' . bin2hex($brand) . '00000000' . bin2hex($brand . 'isom'), 'clip.mp4', $accept, true];
        }

        foreach (['shell.php', 'shell.phtml', 'shell.phar', 'setup.exe', 'page.xhtml'] as $name) {
            yield 'a PDF with the name of a program, ' . $name => [$pdf, $name, 'application/pdf', false];
        }

        yield 'a text with the name of a program' => [bin2hex('hello'), 'shell.php', 'text/plain', false];

        yield 'a PDF with the name of a page' => [$pdf, 'report.html', 'application/pdf', false];

        yield 'a PDF with the name of a picture' => [$pdf, 'photo.png', 'application/pdf', false];
    }

    #[Test]
    public function aFileFieldRefusesAnArrayOrStringTheClientPosted(): void
    {
        $field = FieldFactory::file('doc')->maxSize(10)->accept(['application/pdf']);
        $spoof = ['doc' => ['name' => 'evil.pdf', 'type' => 'application/pdf', 'size' => 1]];

        $error = $this->validate($field, $spoof)['doc'] ?? null;
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.file.not_readable', $error->key);
        // Refused even with no limit set, and a string is no file either.
        self::assertArrayHasKey('doc', $this->validate(FieldFactory::file('doc'), $spoof));
        self::assertArrayHasKey('doc', $this->validate(FieldFactory::file('doc'), ['doc' => 'evil.pdf']));
    }

    #[Test]
    public function aRealUploadOverTheLimitIsRefused(): void
    {
        $error = $this->validate(FieldFactory::file('doc')->maxSize(10), ['doc' => $this->upload(11, 'a.txt')])['doc'] ?? null;

        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.file.too_large', $error->key);
    }

    // --- date: server only --------------------------------------------------

    #[Test]
    public function dateMinRefusesAnEarlierDate(): void
    {
        $field = FieldFactory::date('due')->minDate('2026-12-24');

        self::assertSame([], $this->validate($field, ['due' => '2026-12-24']));
        self::assertSame([], $this->validate($field, ['due' => '2027-01-01']));

        $error = $this->validate($field, ['due' => '2026-12-23'])['due'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.greater_than_or_equal', $error->key);
    }

    #[Test]
    public function dateMaxRefusesALaterDate(): void
    {
        $field = FieldFactory::date('due')->maxDate('2026-12-24');

        self::assertSame([], $this->validate($field, ['due' => '2026-12-24']));
        self::assertSame([], $this->validate($field, ['due' => '2026-01-01']));

        $error = $this->validate($field, ['due' => '2026-12-25'])['due'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.less_than_or_equal', $error->key);
    }

    #[Test]
    public function dateStepCountsDaysFromTheMinimum(): void
    {
        $field = FieldFactory::date('due')->minDate('2026-12-01')->step(7);

        self::assertSame([], $this->validate($field, ['due' => '2026-12-01']));
        self::assertSame([], $this->validate($field, ['due' => '2026-12-15']));

        $error = $this->validate($field, ['due' => '2026-12-10'])['due'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.step', $error->key);
        self::assertSame(7, $error->params['step']);
    }

    #[Test]
    public function datetimeStepCountsSecondsFromTheMinimum(): void
    {
        $field = FieldFactory::datetime('at')->minDate('2026-12-01T09:00')->step(900);

        self::assertSame([], $this->validate($field, ['at' => '2026-12-01T09:15']));
        self::assertSame([], $this->validate($field, ['at' => '2026-12-01T10:30:00']));
        self::assertArrayHasKey('at', $this->validate($field, ['at' => '2026-12-01T09:10']));
    }

    #[Test]
    public function aDateOutsideTheFormatIsAFieldError(): void
    {
        $field = FieldFactory::date('due')->minDate('2026-12-01');

        foreach (['24/12/2026', '2026-02-31', 'tomorrow', '2026-12-24T10:00'] as $bad) {
            $error = $this->validate($field, ['due' => $bad])['due'] ?? null;
            self::assertInstanceOf(FieldMessage::class, $error, $bad);
            self::assertSame('validation.date', $error->key, $bad);
        }
    }

    #[Test]
    public function dateMinMaxAndStepAreNeverEmittedOnTheWire(): void
    {
        $field = FieldFactory::date('due')->minDate('2026-12-01')->maxDate('2026-12-31')->step(7);
        $props = (new InertiaFieldMapper())->map($field->toDefinition())['props'];

        foreach (['min', 'max', 'step', 'minDate', 'maxDate', 'min_date', 'max_date'] as $key) {
            self::assertArrayNotHasKey($key, $props);
        }

        self::assertArrayNotHasKey('validation', $props);
    }

    // --- number -------------------------------------------------------------

    #[Test]
    public function numberMinRefusesASmallerValue(): void
    {
        $field = FieldFactory::integer('qty')->min(5);

        self::assertSame([], $this->validate($field, ['qty' => '5']));

        $error = $this->validate($field, ['qty' => '4'])['qty'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.greater_than_or_equal', $error->key);

        self::assertArrayHasKey('ratio', $this->validate(FieldFactory::decimal('ratio')->min(0.5), ['ratio' => '0.4']));
        self::assertSame([], $this->validate(FieldFactory::decimal('ratio')->min(0.5), ['ratio' => '0.5']));
    }

    #[Test]
    public function numberMaxRefusesALargerValue(): void
    {
        $field = FieldFactory::integer('qty')->max(5);

        self::assertSame([], $this->validate($field, ['qty' => '5']));

        $error = $this->validate($field, ['qty' => '6'])['qty'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.less_than_or_equal', $error->key);

        self::assertArrayHasKey('ratio', $this->validate(FieldFactory::decimal('ratio')->max(1.5), ['ratio' => '1.6']));
    }

    #[Test]
    public function numberStepCountsFromTheMinimum(): void
    {
        $field = FieldFactory::integer('qty')->min(1)->step(5);

        self::assertSame([], $this->validate($field, ['qty' => '1']));
        self::assertSame([], $this->validate($field, ['qty' => '11']));

        $error = $this->validate($field, ['qty' => '10'])['qty'];
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.step', $error->key);

        // From zero without a minimum, and decimals stay exact: 0.3 is a multiple of 0.1.
        self::assertSame([], $this->validate(FieldFactory::integer('n')->step(5), ['n' => '15']));
        self::assertArrayHasKey('n', $this->validate(FieldFactory::integer('n')->step(5), ['n' => '16']));
        self::assertSame([], $this->validate(FieldFactory::decimal('x')->step(0.1), ['x' => '0.3']));
        self::assertArrayHasKey('x', $this->validate(FieldFactory::decimal('x')->step(0.1), ['x' => '0.35']));
    }

    #[Test]
    public function aLargeNumberOffTheStepIsRefused(): void
    {
        $step1 = FieldFactory::decimal('x')->step(1);

        self::assertArrayHasKey('x', $this->validate($step1, ['x' => '10000000000.4']));
        self::assertArrayHasKey('x', $this->validate(FieldFactory::decimal('x')->step(0.1), ['x' => '1000000.05']));
        self::assertSame([], $this->validate($step1, ['x' => '10000000000']));
        self::assertSame([], $this->validate(FieldFactory::decimal('x')->step(0.1), ['x' => '0.3']));
        self::assertSame([], $this->validate(FieldFactory::decimal('x')->step(0.1), ['x' => '1000000.3']));
    }

    // --- support ----------------------------------------------------------

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function validate(object $field, array $values): array
    {
        return (new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap())))->validate([$field], $values);
    }

    private function limit(FieldMessage $message): mixed
    {
        return $message->params['limit'] ?? null;
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mfw');
        self::assertIsString($path);
        file_put_contents($path, $content);

        return $this->files[] = $path;
    }

    private function upload(int $bytes, string $name): UploadedFile
    {
        return new UploadedFile($this->tempFile(str_repeat('a', $bytes)), $name, null, null, true);
    }
}

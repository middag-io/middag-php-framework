<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Middag\Framework\Http\Request\AbstractFormRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * What `AbstractFormRequest::input()` returns (FW-019): query and body merged
 * with the body winning, trim before `''` to `null`, the password keys never
 * trimmed, nested arrays treated alike, and uploaded files never part of it.
 *
 * @internal
 */
#[CoversClass(AbstractFormRequest::class)]
final class AbstractFormRequestInputTest extends TestCase
{
    #[Test]
    public function queryAndBodyAreMergedAndTheBodyWins(): void
    {
        $input = $this->input(new Request(['a' => 'query', 'b' => 'query'], ['a' => 'body', 'c' => 'body']));

        self::assertSame(['a' => 'body', 'c' => 'body', 'b' => 'query'], $input);
    }

    #[Test]
    public function aJsonBodyWinsOverTheQueryToo(): void
    {
        $request = new Request(['a' => 'query', 'b' => 'query'], [], [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"a":"json"}');

        self::assertSame(['a' => 'json', 'b' => 'query'], $this->input($request));
    }

    #[Test]
    public function trimRunsBeforeAnEmptyStringBecomesNull(): void
    {
        $input = $this->input(new Request([], ['name' => '  Ada  ', 'blank' => '   ', 'empty' => '']));

        self::assertSame('Ada', $input['name']);
        self::assertNull($input['blank'], 'a value that is only whitespace is empty after the trim, so null');
        self::assertNull($input['empty']);
    }

    #[Test]
    public function thePasswordKeysAreNotTrimmed(): void
    {
        $input = $this->input(new Request([], [
            'password' => '  secret  ',
            'current_password' => '  old  ',
            'password_confirmation' => '  secret  ',
            'name' => '  Ada  ',
        ]));

        self::assertSame('  secret  ', $input['password']);
        self::assertSame('  old  ', $input['current_password']);
        self::assertSame('  secret  ', $input['password_confirmation']);
        self::assertSame('Ada', $input['name']);
    }

    #[Test]
    public function trimAndNullRunOnNestedArrays(): void
    {
        $input = $this->input(new Request([], ['user' => ['name' => ' Ada ', 'tags' => [' a ', '', ['deep' => '  ']]]]));

        self::assertSame(['name' => 'Ada', 'tags' => ['a', null, ['deep' => null]]], $input['user']);
    }

    #[Test]
    public function uploadedFilesAreNotInput(): void
    {
        $file = new UploadedFile(__FILE__, 'upload.php', 'text/x-php', null, true);

        $input = $this->input(new Request(['q' => '1'], ['name' => 'Ada'], [], [], ['attachment' => $file]));

        self::assertSame(['name' => 'Ada', 'q' => '1'], $input);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        $form = new class extends AbstractFormRequest {
            public function rules(): array
            {
                return [];
            }
        };
        $form->initialize($request);

        return $form->input();
    }
}

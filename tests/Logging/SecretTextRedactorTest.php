<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SecretTextRedactor::class)]
final class SecretTextRedactorTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function itRemovesWhatItRecognises(string $text, string $expected): void
    {
        self::assertSame($expected, (new SecretTextRedactor(new DefaultSecretRedactor()))->redact($text));
    }

    /**
     * The values are joined here so that no scanner takes one for a real key.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        $jwt = 'eyJhbGciOiJub25lIn0.eyJzdWIiOiJ4In0.c2ln';

        yield 'url' => ['mysql://root:p4ss@db.example.org/app is down', 'mysql://[REDACTED]@db.example.org/app is down'];

        yield 'url, password with an at sign' => ['redis://u:a@b@cache.example.org', 'redis://[REDACTED]@cache.example.org'];

        yield 'url with no credentials' => ['GET https://api.example.org/v1?a=1 answered 500', 'GET https://api.example.org/v1?[REDACTED] answered 500'];

        yield 'query parameter' => ['GET https://api.example.org/v1?access_token=abc&a=1', 'GET https://api.example.org/v1?[REDACTED]'];

        yield 'address with an encoded path' => ['GET https://api.example.org/a%20b?q=%41#top', 'GET https://api.example.org/a%20b?[REDACTED]#top'];

        yield 'a question after an address' => ['Is https://api.example.org/v1 up? Yes', 'Is https://api.example.org/v1 up? Yes'];

        yield 'a key in a sentence' => ['key k-111 refused', 'key [REDACTED] refused'];

        yield 'a token in a sentence' => ['The token "ab12-cd" expired', 'The token "[REDACTED]" expired'];

        yield 'a key that is a word or a number' => ['key order refused, key 42 missing, token expired', 'key order refused, key 42 missing, token expired'];

        yield 'the key of a table or of a list' => ["Duplicate entry for key 'uq_mail_2', foreign key fk_order_1, array key \"item2\"", "Duplicate entry for key 'uq_mail_2', foreign key fk_order_1, array key \"item2\""];

        yield 'the key of a call and of an order' => ['Idempotency-Key: order-42, sort key=created_at2', 'Idempotency-Key: order-42, sort key=created_at2'];

        yield 'a query with a space inside' => ['GET https://api.example.org/v1?name=Ana Silva&doc=77 answered 500', 'GET https://api.example.org/v1?[REDACTED] answered 500'];

        yield 'a query with a space, between quotes' => ['returned for "https://api.example.org/v1?doc=77&name=Ana Silva".', 'returned for "https://api.example.org/v1?[REDACTED]".'];

        yield 'an e-mail inside a field' => ['refused for ana@example.org', 'refused for ana@example.org'];

        yield 'authorization header' => ['Authorization: Bearer abc.def refused', 'Authorization: [REDACTED] refused'];

        yield 'authorization with a list of parameters' => ['Authorization: Digest username="u", response="r1"', 'Authorization: [REDACTED]'];

        yield 'authorization placeholder' => ['Authorization: {decision} for {user}', 'Authorization: {decision} for {user}'];

        yield 'authorization in json' => ['{"Authorization":"Bearer abc","id":"9"}', '{"Authorization":"[REDACTED]","id":"9"}'];

        yield 'cookie with a quoted value' => ['Cookie: a="1"; session=s3', 'Cookie: [REDACTED]'];

        yield 'cookie in json' => ['{"Cookie":"a=1; b=2","id":"9"}', '{"Cookie":"[REDACTED]","id":"9"}'];

        yield 'the word cookie' => ['Invalid cookie: consent missing for user 42', 'Invalid cookie: consent missing for user 42'];

        yield 'cookie at the end of a line' => ["Cookie:\nnext=line", "Cookie:\nnext=line"];

        yield 'short basic credential' => ['sent Basic dXNlcjpwYXNz ok', 'sent Basic [REDACTED] ok'];

        yield 'a long word after basic' => ['Basic internationalization failed', 'Basic internationalization failed'];

        yield 'php array' => ["['password' => 'abc', 'id' => 9]", "['password' => '[REDACTED]', 'id' => 9]"];

        yield 'cookie header' => ["Cookie: a=1; b=2\nHost: x", "Cookie: [REDACTED]\nHost: x"];

        yield 'bearer in a sentence' => ['sent Bearer abcdefghijklmn0p to it', 'sent Bearer [REDACTED] to it'];

        yield 'the word basic' => ['Basic validation failed', 'Basic validation failed'];

        yield 'header name with dashes' => ['X-Api-Key: k-123', 'X-Api-Key: [REDACTED]'];

        yield 'web token' => ['rejected ' . $jwt . ' today', 'rejected [REDACTED] today'];

        yield 'provider key' => ['key sk_live_abcdefgh1234 is revoked', 'key [REDACTED] is revoked'];

        yield 'json in a json string' => ['{"body":"{\"token\":\"abc\",\"id\":\"9\"}"}', '{"body":"{\"token\":\"[REDACTED]\",\"id\":\"9\"}"}'];

        yield 'a key inside a redacted value' => ['Invalid credentials: password: abc', 'Invalid credentials: [REDACTED] [REDACTED]'];

        yield 'two keys in a row' => ['auth: token: abc expired', 'auth: [REDACTED] [REDACTED] expired'];

        yield 'authorization with a quoted parameter' => ['Authorization: Token token="abc"', 'Authorization: [REDACTED]"[REDACTED]"'];

        yield 'encrypted web token' => ['access_token=eyJhbGci.a1.b2.c3.d4', 'access_token=[REDACTED]'];

        yield 'provider key inside a longer value' => ['secret=sk_live_abcdefgh+tail', 'secret=[REDACTED]'];

        yield 'url inside a value' => ['password=ab://cd@tail', 'password=[REDACTED]'];

        yield 'quote that never closes' => ['password="a b c', 'password=[REDACTED]'];

        yield 'cookie quote that never closes' => ['Cookie: a=1; b="x y', 'Cookie: [REDACTED]'];

        yield 'text after a cookie' => ['Invalid Cookie: sid=1 for user 42', 'Invalid Cookie: [REDACTED] for user 42'];

        yield 'json value with a quote in it' => ['{"password":"a\"b c","id":"9"}', '{"password":"[REDACTED]","id":"9"}'];

        yield 'signature of an address' => ['https://files.example.org/a?sig=a%2Bb%3D&design=1', 'https://files.example.org/a?[REDACTED]'];

        yield 'place of a line' => ['thrown at /srv/app/Auth.php:42', 'thrown at /srv/app/Auth.php:42'];

        yield 'value that only begins as a line' => ['secret.php:42abc', 'secret.php:[REDACTED]'];

        yield 'session and sign with a value that is no word' => ['session: 5f2a9c, sign: 9f8e, session = abc, session => abc, session:"abc", sign: abcdefghijklmnopqrstuvwxyz', 'session: [REDACTED], sign: [REDACTED], session = [REDACTED], session => [REDACTED], session:"[REDACTED]", sign: [REDACTED]'];

        yield 'call' => ['in TokenStore::read() line 7', 'in TokenStore::read() line 7'];

        yield 'no secret' => ['order 42 not found: status=open', 'order 42 not found: status=open'];
    }

    #[Test]
    #[DataProvider('messages')]
    public function theMessageOfALineNamesNobody(string $message, string $expected): void
    {
        self::assertSame($expected, (new SecretTextRedactor(new DefaultSecretRedactor()))->redactMessage($message));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function messages(): iterable
    {
        yield 'a fixed name' => ['order_created', 'order_created'];

        yield 'e-mail' => ['order 42 of ana.b+1@school.example, late', 'order 42 of [REDACTED], late'];

        yield 'e-mail after a name' => ['to:ana@school.example.', 'to:[REDACTED].'];

        yield 'e-mail with an accent' => ['José@escola.example saiu', '[REDACTED] saiu'];

        yield 'encoded e-mail' => ['user ana%40school.example left', 'user [REDACTED] left'];

        yield 'phone' => ['call +1 202-555-0123.', 'call [REDACTED].'];

        yield 'password of an address' => ['mysql://root:p4ss@db.example/app', 'mysql://[REDACTED]@db.example/app'];

        yield 'what looks like one' => ['package a/b@2.1.0, at 10:00:00+0000, 1+1, @example.org', 'package a/b@2.1.0, at 10:00:00+0000, 1+1, @example.org'];

        yield 'a file and an address of git' => ['logo@2x.png of git@github.com:acme/shop.git', 'logo@2x.png of git@github.com:acme/shop.git'];

        yield 'bytes that are no text' => ["ana@school.example \xff", "[REDACTED] \xff"];
    }

    #[Test]
    public function aRedactorOfTheProjectIsAskedAboutEachPair(): void
    {
        $exact = new class implements SecretRedactorInterface {
            public function redact(array $context): array
            {
                return array_map(static fn (mixed $value): string => '[hidden]', array_intersect_key($context, ['session' => 1, 'sign' => 1])) + $context;
            }
        };

        self::assertSame('session: [hidden], sign: [hidden], other: b', (new SecretTextRedactor($exact))->redact('session: morning, sign: Leo, other: b'));
        self::assertSame('Session: [REDACTED], sign: Leo', (new SecretTextRedactor(new DefaultSecretRedactor(['session'])))->redact('Session: morning, sign: Leo'));
    }

    #[Test]
    public function aTextAlreadyRedactedStaysAsItIs(): void
    {
        $redactor = new SecretTextRedactor(new DefaultSecretRedactor());

        foreach (self::texts() as $name => [$text]) {
            $once = $redactor->redact($text);
            self::assertSame($once, $redactor->redact($once), $name);
        }
    }

    #[Test]
    public function aLongTextIsCutAtAWordAndCostsLittleMemory(): void
    {
        $redactor = new SecretTextRedactor(new DefaultSecretRedactor());

        $text = $redactor->redact(str_repeat('word ', 6_550) . 'mysql://root:' . str_repeat('p', 200) . '@db.example.org');
        self::assertStringEndsWith('word [cut]', $text);
        self::assertStringNotContainsString('mysql', $text);

        $quoted = $redactor->redact(str_repeat('word ', 6_500) . 'password="' . str_repeat('abc ', 100) . '"');
        self::assertStringNotContainsString('abc', $quoted);

        $json = $redactor->redact('{' . str_repeat('"id":42,', 5_000) . '}');
        self::assertStringEndsWith('"id":42,[cut]', $json, 'a text with no space is cut at a delimiter');
        self::assertGreaterThan(32_000, strlen($json));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $redactor->redact('Invalid value: ' . str_repeat('a:', 15_000));
        $redactor->redact('Invalid value: ' . str_repeat('a:', 500_000));
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}

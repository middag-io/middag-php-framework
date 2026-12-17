<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Validation;

use Stringable;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Bic;
use Symfony\Component\Validator\Constraints\ExpressionSyntax;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Yaml;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The one rule for which violation placeholders never leave the server, shared
 * by the form engine and the HTTP validation answer so the two cannot drift.
 *
 * A placeholder is private when its value is posted input or a server detail:
 * `value` (the input), `file` (a temp path), `name` and `extension` of a File
 * (the client's file name), `error` of a Yaml and `syntax_error` of an
 * ExpressionSyntax (both quote the posted text), a comparison against another property (`compared_value`, set next to `compared_value_path`) and a Range
 * limit read from another property (`min`, `max`, `limit`, set next to
 * `min_limit_path` / `max_limit_path`) and a Bic's IBAN read from another
 * property (`iban`, set next to `iban_path`). An AtLeastOneOf message is the
 * constraint's own message only: Symfony appends the nested messages, which
 * hold the posted value. A private placeholder is dropped from
 * the params and renders in the text as the neutral `…`, or as the property
 * path when the value came from another field (the message names the field).
 *
 * @internal
 */
final class ViolationPrivacy
{
    /** What stands in for a private value that has no field to name. */
    public const string NEUTRAL = '…';

    /**
     * Placeholders that are private only for one constraint and its
     * subclasses, because only that constraint puts posted input in them:
     * the client's file name of a File, the parser error of a Yaml and the
     * syntax error of an ExpressionSyntax, which both quote the posted text.
     * Another constraint keeps its own placeholders of the same name.
     */
    private const array CONSTRAINT_MASKS = [
        File::class => ['name', 'extension'],
        Yaml::class => ['error'],
        ExpressionSyntax::class => ['syntax_error'],
    ];

    /**
     * The text that replaces each private placeholder, by name (no delimiters).
     *
     * `$limitSide` is `min` or `max` when the violation code says which Range
     * bound `limit` carries (see {@see self::limitSide()}); null when unknown.
     * `$constraint` is the violated constraint: the placeholders private to
     * one constraint (see {@see self::CONSTRAINT_MASKS}) are masked only for
     * it, and for every violation when the caller does not know the
     * constraint. `$constraintMasks` false leaves those out: for params the
     * violation's own constraint has already masked (the validation error
     * bag), where only the constraint-independent masks are left to apply.
     *
     * @param array<int|string, mixed> $params
     *
     * @return array<string, string>
     */
    public static function masks(array $params, ?string $limitSide = null, ?Constraint $constraint = null, bool $constraintMasks = true): array
    {
        $byName = [];

        foreach ($params as $key => $value) {
            $byName[self::name($key)] = $value;
        }

        $masks = ['value' => self::NEUTRAL, 'file' => self::NEUTRAL];

        if ($constraintMasks) {
            foreach (self::CONSTRAINT_MASKS as $class => $names) {
                if (!$constraint instanceof Constraint || $constraint instanceof $class) {
                    foreach ($names as $name) {
                        $masks[$name] = self::NEUTRAL;
                    }
                }
            }
        }

        if (isset($byName['iban_path'])) {
            $masks['iban'] = self::text($byName['iban_path']) ?? self::NEUTRAL;
        }

        if (isset($byName['compared_value_path'])) {
            $path = self::text($byName['compared_value_path']) ?? self::NEUTRAL;
            $masks['compared_value'] = $path;
            $masks['compared_value_type'] = self::NEUTRAL;
        }

        $paths = [];

        foreach (['min', 'max'] as $bound) {
            $path = $byName[$bound . '_limit_path'] ?? null;

            if ($path === null) {
                continue;
            }

            $paths[$bound] = self::text($path) ?? self::NEUTRAL;
            $masks[$bound] = $paths[$bound];
        }

        if ($paths !== []) {
            if ($limitSide !== null) {
                if (isset($paths[$limitSide])) {
                    $masks['limit'] = $paths[$limitSide];
                }
            } else {
                $masks['limit'] = count($paths) === 1 ? reset($paths) : self::NEUTRAL;
            }
        }

        return $masks;
    }

    /**
     * The violation parameters, plus `{{ iban_path }}` when a Bic reads its
     * IBAN from another property (the violation holds the IBAN, not where it
     * came from).
     *
     * @return array<int|string, mixed>
     */
    public static function parameters(ConstraintViolationInterface $violation): array
    {
        $params = $violation->getParameters();
        $constraint = $violation->getConstraint();

        if ($constraint instanceof Bic && $constraint->ibanPropertyPath !== null && $constraint->ibanPropertyPath !== '') {
            $params['{{ iban_path }}'] = $constraint->ibanPropertyPath;
        }

        return $params;
    }

    /**
     * The message text of a violation with every private value taken out: the
     * template rendered with the masked params, or the constraint's own
     * message for an AtLeastOneOf, through the translator in `validators`
     * (the identity translator when there is none).
     *
     * @param array<int|string, mixed> $params {@see self::parameters()}
     * @param array<string, string>    $masks
     */
    public static function message(ConstraintViolationInterface $violation, array $params, array $masks, ?TranslatorInterface $translator = null): string
    {
        $constraint = $violation->getConstraint();

        if ($constraint instanceof AtLeastOneOf) {
            return $translator instanceof TranslatorInterface
                ? $translator->trans($constraint->message, [], 'validators')
                : (new IdentityTranslator())->trans($constraint->message);
        }

        return self::render($violation->getMessageTemplate(), $params, $masks, $violation->getPlural(), $translator)
            ?? (string) $violation->getMessage();
    }

    /**
     * Which Range bound `limit` carries for a violation code: `max` for too
     * high, `min` for too low, null for anything else.
     */
    public static function limitSide(?string $code): ?string
    {
        return match ($code) {
            Range::TOO_HIGH_ERROR => 'max',
            Range::TOO_LOW_ERROR => 'min',
            default => null,
        };
    }

    /**
     * The placeholder name without Symfony's `{{ }}` or `%` delimiters.
     */
    public static function name(int|string $key): string
    {
        return trim((string) $key, '{}% ');
    }

    /**
     * The params without the private placeholders.
     *
     * A filter: it drops entries and keeps the keys of those it returns, so a
     * caller that passes a string-keyed map gets one back.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, mixed>    $params
     * @param array<string, string> $masks
     *
     * @return array<TKey, mixed>
     */
    public static function withoutPrivate(array $params, array $masks): array
    {
        return array_filter($params, static fn (int|string $key): bool => !isset($masks[self::name($key)]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The params with every masked placeholder holding its mask, for an
     * interpolation that must not echo the private value.
     *
     * @param array<int|string, mixed> $params
     * @param array<string, string>    $masks
     *
     * @return array<int|string, mixed>
     */
    public static function masked(array $params, array $masks): array
    {
        foreach ($params as $key => $value) {
            $name = self::name($key);

            if (isset($masks[$name])) {
                $params[$key] = $masks[$name];
            }
        }

        return $params;
    }

    /**
     * The message rendered from its template with the masked params, as
     * Symfony renders it (plural forms included), through the given translator
     * in `$domain` (the identity translator when there is none); null when the
     * params hold no masked placeholder, so the message the validator resolved
     * can stay as it is. With a translator the decision reads the params, not
     * the template: a translation may add a masked placeholder the source
     * template lacks, and the message the validator resolved would then carry
     * the raw value. Without one the render is English only, so a template that
     * names no masked placeholder keeps the validator's message.
     *
     * @param array<int|string, mixed> $params
     * @param array<string, string>    $masks
     */
    public static function render(string $template, array $params, array $masks, ?int $plural = null, ?TranslatorInterface $translator = null, string $domain = 'validators'): ?string
    {
        if (!self::holdsMasked($params, $masks)) {
            return null;
        }

        // Without the validator's translator the render cannot reproduce the
        // locale of the message the validator resolved, so it keeps that
        // message unless the source template itself names a masked placeholder.
        if (!$translator instanceof TranslatorInterface && !self::mentionsMasked($template, $masks)) {
            return null;
        }

        $replace = [];

        foreach (self::masked($params, $masks) as $key => $value) {
            $text = self::text($value);

            if ($text !== null) {
                $replace[(string) $key] = $text;
            }
        }

        if ($plural !== null) {
            $replace['%count%'] = (string) $plural;
        }

        return $translator instanceof TranslatorInterface
            ? $translator->trans($template, $replace, $domain)
            : (new IdentityTranslator())->trans($template, $replace);
    }

    /**
     * @param array<string, string> $masks
     */
    private static function mentionsMasked(string $template, array $masks): bool
    {
        foreach (array_keys($masks) as $name) {
            if (str_contains($template, '{{ ' . $name . ' }}') || str_contains($template, '%' . $name . '%')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $params
     * @param array<string, string>    $masks
     */
    private static function holdsMasked(array $params, array $masks): bool
    {
        foreach (array_keys($params) as $key) {
            if (isset($masks[self::name($key)])) {
                return true;
            }
        }

        return false;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
    }
}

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

/**
 * Translates the Unicode property escapes a `v`-flag ECMAScript pattern may
 * hold (`\p{L}`, `\p{Lu}`, `\p{Letter}`, `\p{gc=L}`, `\p{Script=Latin}`,
 * `\p{sc=Latn}`, `\p{scx=Greek}`) to the PCRE escape that selects the same
 * characters, or refuses them.
 *
 * Only the properties both engines define alike are accepted: the General
 * Category values (long and short names) and the Script / Script_Extensions
 * values (long and short names). ECMAScript matches these names exactly (case
 * and underscores included) while PCRE reads them loosely, so the accepted
 * names are listed here and anything else is refused. The binary properties
 * (`\p{Alphabetic}`, `\p{Emoji}`, ...) are refused: PCRE has no escape that
 * is guaranteed to match them.
 *
 * @internal
 */
final class UnicodeProperties
{
    /**
     * General_Category value (long and short names) => the PCRE short name.
     */
    private const array CATEGORIES = [
        'L' => 'L', 'Letter' => 'L',
        'LC' => 'L&', 'Cased_Letter' => 'L&',
        'Lu' => 'Lu', 'Uppercase_Letter' => 'Lu',
        'Ll' => 'Ll', 'Lowercase_Letter' => 'Ll',
        'Lt' => 'Lt', 'Titlecase_Letter' => 'Lt',
        'Lm' => 'Lm', 'Modifier_Letter' => 'Lm',
        'Lo' => 'Lo', 'Other_Letter' => 'Lo',
        'M' => 'M', 'Mark' => 'M', 'Combining_Mark' => 'M',
        'Mn' => 'Mn', 'Nonspacing_Mark' => 'Mn',
        'Mc' => 'Mc', 'Spacing_Mark' => 'Mc',
        'Me' => 'Me', 'Enclosing_Mark' => 'Me',
        'N' => 'N', 'Number' => 'N',
        'Nd' => 'Nd', 'Decimal_Number' => 'Nd', 'digit' => 'Nd',
        'Nl' => 'Nl', 'Letter_Number' => 'Nl',
        'No' => 'No', 'Other_Number' => 'No',
        'P' => 'P', 'Punctuation' => 'P', 'punct' => 'P',
        'Pc' => 'Pc', 'Connector_Punctuation' => 'Pc',
        'Pd' => 'Pd', 'Dash_Punctuation' => 'Pd',
        'Ps' => 'Ps', 'Open_Punctuation' => 'Ps',
        'Pe' => 'Pe', 'Close_Punctuation' => 'Pe',
        'Pi' => 'Pi', 'Initial_Punctuation' => 'Pi',
        'Pf' => 'Pf', 'Final_Punctuation' => 'Pf',
        'Po' => 'Po', 'Other_Punctuation' => 'Po',
        'S' => 'S', 'Symbol' => 'S',
        'Sm' => 'Sm', 'Math_Symbol' => 'Sm',
        'Sc' => 'Sc', 'Currency_Symbol' => 'Sc',
        'Sk' => 'Sk', 'Modifier_Symbol' => 'Sk',
        'So' => 'So', 'Other_Symbol' => 'So',
        'Z' => 'Z', 'Separator' => 'Z',
        'Zs' => 'Zs', 'Space_Separator' => 'Zs',
        'Zl' => 'Zl', 'Line_Separator' => 'Zl',
        'Zp' => 'Zp', 'Paragraph_Separator' => 'Zp',
        'C' => 'C', 'Other' => 'C',
        'Cc' => 'Cc', 'Control' => 'Cc', 'cntrl' => 'Cc',
        'Cf' => 'Cf', 'Format' => 'Cf',
        'Cs' => 'Cs', 'Surrogate' => 'Cs',
        'Co' => 'Co', 'Private_Use' => 'Co',
        'Cn' => 'Cn', 'Unassigned' => 'Cn',
    ];

    /**
     * The Script and Script_Extensions values (long and short names) that
     * ECMAScript and PCRE both define.
     */
    private const array SCRIPTS = [
        'Adlam', 'Ahom', 'Anatolian_Hieroglyphs', 'Arabic', 'Armenian', 'Avestan', 'Balinese', 'Bamum', 'Bassa_Vah',
        'Batak', 'Bengali', 'Beria_Erfe', 'Bhaiksuki', 'Bopomofo', 'Brahmi', 'Braille', 'Buginese', 'Buhid',
        'Canadian_Aboriginal', 'Carian', 'Caucasian_Albanian', 'Chakma', 'Cham', 'Cherokee', 'Chorasmian', 'Common',
        'Coptic', 'Cuneiform', 'Cypriot', 'Cypro_Minoan', 'Cyrillic', 'Deseret', 'Devanagari', 'Dives_Akuru',
        'Dogra', 'Duployan', 'Egyptian_Hieroglyphs', 'Elbasan', 'Elymaic', 'Ethiopic', 'Garay', 'Georgian',
        'Glagolitic', 'Gothic', 'Grantha', 'Greek', 'Gujarati', 'Gunjala_Gondi', 'Gurmukhi', 'Gurung_Khema', 'Han',
        'Hangul', 'Hanifi_Rohingya', 'Hanunoo', 'Hatran', 'Hebrew', 'Hiragana', 'Imperial_Aramaic', 'Inherited',
        'Inscriptional_Pahlavi', 'Inscriptional_Parthian', 'Javanese', 'Kaithi', 'Kannada', 'Katakana', 'Kawi',
        'Kayah_Li', 'Kharoshthi', 'Khitan_Small_Script', 'Khmer', 'Khojki', 'Khudawadi', 'Kirat_Rai', 'Lao', 'Latin',
        'Lepcha', 'Limbu', 'Linear_A', 'Linear_B', 'Lisu', 'Lycian', 'Lydian', 'Mahajani', 'Makasar', 'Malayalam',
        'Mandaic', 'Manichaean', 'Marchen', 'Masaram_Gondi', 'Medefaidrin', 'Meetei_Mayek', 'Mende_Kikakui',
        'Meroitic_Cursive', 'Meroitic_Hieroglyphs', 'Miao', 'Modi', 'Mongolian', 'Mro', 'Multani', 'Myanmar',
        'Nabataean', 'Nag_Mundari', 'Nandinagari', 'Nko', 'New_Tai_Lue', 'Newa', 'Nushu', 'Nyiakeng_Puachue_Hmong',
        'Ogham', 'Ol_Chiki', 'Ol_Onal', 'Old_Hungarian', 'Old_Italic', 'Old_North_Arabian', 'Old_Permic',
        'Old_Persian', 'Old_Sogdian', 'Old_South_Arabian', 'Old_Turkic', 'Old_Uyghur', 'Oriya', 'Osage', 'Osmanya',
        'Pahawh_Hmong', 'Palmyrene', 'Pau_Cin_Hau', 'Phags_Pa', 'Phoenician', 'Psalter_Pahlavi', 'Rejang', 'Runic',
        'Samaritan', 'Saurashtra', 'Sharada', 'Shavian', 'Siddham', 'SignWriting', 'Sinhala', 'Sogdian',
        'Sora_Sompeng', 'Soyombo', 'Sundanese', 'Sunuwar', 'Syloti_Nagri', 'Syriac', 'Tagalog', 'Tagbanwa', 'Tai_Le',
        'Tai_Tham', 'Tai_Viet', 'Takri', 'Tamil', 'Tangsa', 'Tangut', 'Telugu', 'Thaana', 'Thai', 'Tibetan',
        'Tifinagh', 'Tirhuta', 'Todhri', 'Tolong_Siki', 'Toto', 'Tulu_Tigalari', 'Ugaritic', 'Vai', 'Vithkuqi',
        'Wancho', 'Warang_Citi', 'Yezidi', 'Yi', 'Zanabazar_Square', 'Unknown', 'Adlm', 'Hluw', 'Arab', 'Armn',
        'Avst', 'Bali', 'Bamu', 'Bass', 'Batk', 'Beng', 'Berf', 'Bhks', 'Bopo', 'Brah', 'Brai', 'Bugi', 'Buhd',
        'Cans', 'Cari', 'Aghb', 'Cakm', 'Cher', 'Chrs', 'Zyyy', 'Copt', 'Qaac', 'Xsux', 'Cprt', 'Cpmn', 'Cyrl',
        'Dsrt', 'Deva', 'Diak', 'Dogr', 'Dupl', 'Egyp', 'Elba', 'Elym', 'Ethi', 'Gara', 'Geor', 'Glag', 'Goth',
        'Gran', 'Grek', 'Gujr', 'Gong', 'Guru', 'Gukh', 'Hani', 'Hang', 'Rohg', 'Hano', 'Hatr', 'Hebr', 'Hira',
        'Armi', 'Zinh', 'Qaai', 'Phli', 'Prti', 'Java', 'Kthi', 'Knda', 'Kana', 'Kali', 'Khar', 'Kits', 'Khmr',
        'Khoj', 'Sind', 'Krai', 'Laoo', 'Latn', 'Lepc', 'Limb', 'Lina', 'Linb', 'Lyci', 'Lydi', 'Mahj', 'Maka',
        'Mlym', 'Mand', 'Mani', 'Marc', 'Gonm', 'Medf', 'Mtei', 'Mend', 'Merc', 'Mero', 'Plrd', 'Mong', 'Mroo',
        'Mult', 'Mymr', 'Nbat', 'Nagm', 'Nand', 'Nkoo', 'Talu', 'Nshu', 'Hmnp', 'Ogam', 'Olck', 'Onao', 'Hung',
        'Ital', 'Narb', 'Perm', 'Xpeo', 'Sogo', 'Sarb', 'Orkh', 'Ougr', 'Orya', 'Osge', 'Osma', 'Hmng', 'Palm',
        'Pauc', 'Phag', 'Phnx', 'Phlp', 'Rjng', 'Runr', 'Samr', 'Saur', 'Shrd', 'Shaw', 'Sidd', 'Sgnw', 'Sinh',
        'Sogd', 'Sora', 'Soyo', 'Sund', 'Sunu', 'Sylo', 'Syrc', 'Tglg', 'Tagb', 'Tale', 'Lana', 'Tavt', 'Takr',
        'Taml', 'Tnsa', 'Tang', 'Telu', 'Thaa', 'Tibt', 'Tfng', 'Tirh', 'Todr', 'Tutg', 'Ugar', 'Vaii', 'Vith',
        'Wcho', 'Wara', 'Yezi', 'Yiii', 'Zanb', 'Zzzz', 'Tols',
    ];

    private function __construct() {}

    /**
     * Translate the property `\p{name}` or `\p{name=value}` to a PCRE escape.
     *
     * @return null|string `\p{..}` / `\P{..}`, or null when the property is not supported
     */
    public static function toPcre(string $name, ?string $value, bool $negated): ?string
    {
        $escape = $negated ? '\P' : '\p';

        if ($value === null) {
            // A lone name is a General_Category value (a lone script name is a syntax error).
            return isset(self::CATEGORIES[$name]) ? $escape . '{' . self::CATEGORIES[$name] . '}' : null;
        }

        if ($name === 'General_Category' || $name === 'gc') {
            return isset(self::CATEGORIES[$value]) ? $escape . '{' . self::CATEGORIES[$value] . '}' : null;
        }

        if (!in_array($value, self::SCRIPTS, true)) {
            return null;
        }

        return match ($name) {
            'Script', 'sc' => $escape . '{sc:' . $value . '}',
            'Script_Extensions', 'scx' => $escape . '{scx:' . $value . '}',
            default => null,
        };
    }
}

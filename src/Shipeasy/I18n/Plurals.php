<?php

declare(strict_types=1);

namespace Shipeasy\I18n;

/**
 * Plural selection for the server-side {@see \Shipeasy\Engine::t()}, mirroring
 * sdk-ts's `i18n.t()` and a straight port of sdk-ruby's `Shipeasy::I18n::Plurals`:
 *
 * 1. Suffix keys — with a numeric `count`, `t('q.count', ['count' => 5])` looks
 *    up `q.count.<category>` (zero/one/two/few/many/other), then `q.count.other`,
 *    then `q.count`.
 * 2. ICU `plural` / `selectordinal` blocks in a value are expanded by
 *    {@see Message}, which asks this class for the category.
 *
 * The CLDR cardinal and ordinal rules are inlined below instead of asking
 * ext-intl: intl is optional for this package, and the same template must pick
 * the same branch on every host — with or without intl, and in every Shipeasy
 * server SDK (the cardinal table is identical to the Ruby one). Any locale not
 * listed uses the English rule.
 *
 * @internal Use Engine::t() / Shipeasy\t(); the helpers here are public for tests.
 */
final class Plurals
{
    /** Language → rule family. Same locales, same rules as sdk-ruby's RULES. */
    private const RULES = [
        'en' => 'one_other', 'de' => 'one_other', 'nl' => 'one_other', 'sv' => 'one_other',
        'da' => 'one_other', 'nb' => 'one_other', 'no' => 'one_other', 'fi' => 'one_other',
        'et' => 'one_other', 'it' => 'one_other', 'es' => 'one_other', 'ca' => 'one_other',
        'el' => 'one_other', 'hu' => 'one_other', 'tr' => 'one_other', 'bg' => 'one_other',
        'he' => 'one_other',
        'fr' => 'zero_one', 'pt' => 'zero_one',
        'ru' => 'east_slavic', 'uk' => 'east_slavic', 'be' => 'east_slavic',
        'pl' => 'polish',
        'cs' => 'czech', 'sk' => 'czech',
        'ar' => 'arabic',
        'ja' => 'other', 'zh' => 'other', 'ko' => 'other', 'vi' => 'other', 'th' => 'other',
        'id' => 'other', 'ms' => 'other',
    ];

    /**
     * Language → CLDR ORDINAL rule family (`selectordinal`), for every language
     * RULES covers. Unlisted ⇒ the English rule, as for cardinals.
     */
    private const ORDINAL_RULES = [
        'en' => 'en',
        'de' => 'other', 'nl' => 'other', 'da' => 'other', 'nb' => 'other', 'no' => 'other',
        'fi' => 'other', 'et' => 'other', 'es' => 'other', 'el' => 'other', 'tr' => 'other',
        'bg' => 'other', 'he' => 'other', 'pt' => 'other', 'ru' => 'other', 'pl' => 'other',
        'cs' => 'other', 'sk' => 'other', 'ar' => 'other', 'ja' => 'other', 'zh' => 'other',
        'ko' => 'other', 'th' => 'other', 'id' => 'other',
        'sv' => 'sv',
        'it' => 'it',
        'ca' => 'ca',
        'hu' => 'hu',
        'fr' => 'one_is_1', 'vi' => 'one_is_1', 'ms' => 'one_is_1',
        'uk' => 'uk',
        'be' => 'be',
    ];

    /**
     * CLDR category of $n in $locale — `cardinal` (plural, the default) or
     * `ordinal` (selectordinal). Accepts a profile (`ru:prod`) or a BCP 47 /
     * POSIX tag (`pt-BR`, `pt_BR`); only the language is consulted.
     */
    public static function category(?string $locale, int|float $n, string $type = 'cardinal'): string
    {
        $parts = preg_split('/[:_\-]/', (string) $locale);
        $lang = strtolower($parts[0] ?? '');
        if ($type === 'ordinal') return self::ordinal($lang, $n);
        // CLDR `v != 0`: a value with a fraction is never "one" in English etc.
        // 1.0 counts as an integer, as in Ruby (n == n.floor).
        $int = is_int($n) || $n == floor($n);
        $abs = abs($n);
        $i = (int) floor($abs);

        switch (self::RULES[$lang] ?? 'one_other') {
            case 'other':
                return 'other';
            case 'zero_one': // fr, pt
                return $i === 0 || $i === 1 ? 'one' : 'other';
            case 'east_slavic':
                if (!$int) return 'other';
                $m10 = $i % 10;
                $m100 = $i % 100;
                if ($m10 === 1 && $m100 !== 11) return 'one';
                if ($m10 >= 2 && $m10 <= 4 && !($m100 >= 12 && $m100 <= 14)) return 'few';
                return 'many';
            case 'polish':
                if (!$int) return 'other';
                $m10 = $i % 10;
                $m100 = $i % 100;
                if ($i === 1) return 'one';
                if ($m10 >= 2 && $m10 <= 4 && !($m100 >= 12 && $m100 <= 14)) return 'few';
                return 'many';
            case 'czech':
                if (!$int) return 'many';
                if ($i === 1) return 'one';
                if ($i >= 2 && $i <= 4) return 'few';
                return 'other';
            case 'arabic':
                if (!$int) return 'other';
                $m100 = $i % 100;
                if ($i === 0) return 'zero';
                if ($i === 1) return 'one';
                if ($i === 2) return 'two';
                if ($m100 >= 3 && $m100 <= 10) return 'few';
                if ($m100 >= 11 && $m100 <= 99) return 'many';
                return 'other';
            default: // one_other
                return $int && $i === 1 ? 'one' : 'other';
        }
    }

    /**
     * Numeric, finite `count` from a variables array, else null. A numeric
     * STRING is not a count (Ruby ignores it too) — it is still interpolated.
     *
     * @param array<string|int, mixed> $variables
     */
    public static function countOf(array $variables): int|float|null
    {
        $c = $variables['count'] ?? null;
        if (is_int($c)) return $c;
        if (is_float($c) && is_finite($c)) return $c;
        return null;
    }

    /**
     * Keys to try, in order, for $key given the variables.
     *
     * @param array<string|int, mixed> $variables
     * @return array<int, string>
     */
    public static function candidateKeys(string $key, array $variables, ?string $locale): array
    {
        $n = self::countOf($variables);
        if ($n === null) return [$key];
        $cat = self::category($locale, $n);
        return $cat === 'other' ? ["$key.other", $key] : ["$key.$cat", "$key.other", $key];
    }

    /** CLDR ordinal category; a value with a fraction is always `other`. */
    private static function ordinal(string $lang, int|float $n): string
    {
        $abs = abs($n);
        if ($abs != floor($abs)) return 'other';
        $i = (int) $abs;
        $m10 = $i % 10;
        $m100 = $i % 100;
        switch (self::ORDINAL_RULES[$lang] ?? 'en') {
            case 'other':
                return 'other';
            case 'one_is_1': // fr, vi, ms
                return $i === 1 ? 'one' : 'other';
            case 'sv':
                return ($m10 === 1 || $m10 === 2) && $m100 !== 11 && $m100 !== 12 ? 'one' : 'other';
            case 'it':
                return in_array($i, [8, 11, 80, 800], true) ? 'many' : 'other';
            case 'ca':
                if ($i === 1 || $i === 3) return 'one';
                if ($i === 2) return 'two';
                if ($i === 4) return 'few';
                return 'other';
            case 'hu':
                return $i === 1 || $i === 5 ? 'one' : 'other';
            case 'uk':
                return $m10 === 3 && $m100 !== 13 ? 'few' : 'other';
            case 'be':
                return ($m10 === 2 || $m10 === 3) && $m100 !== 12 && $m100 !== 13 ? 'few' : 'other';
            default: // en
                if ($m10 === 1 && $m100 !== 11) return 'one';
                if ($m10 === 2 && $m100 !== 12) return 'two';
                if ($m10 === 3 && $m100 !== 13) return 'few';
                return 'other';
        }
    }
}

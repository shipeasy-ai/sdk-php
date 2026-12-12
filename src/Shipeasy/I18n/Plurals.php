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
 * 2. ICU blocks in a value — `{count, plural, =0 {…} one {# …} other {# …}}`;
 *    `#` is the count and an exact `=N` branch wins over the category.
 *
 * The CLDR cardinal rules are inlined below instead of asking ext-intl: intl is
 * optional for this package, and the same template must pick the same branch on
 * every host — with or without intl, and in every Shipeasy server SDK (the table
 * is identical to the Ruby one). Any locale not listed uses the English rule.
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

    private const HEAD = '/\{\s*(\w+)\s*,\s*plural\s*,/';

    /**
     * CLDR cardinal category of $n in $locale. Accepts a profile (`ru:prod`) or a
     * BCP 47 / POSIX tag (`pt-BR`, `pt_BR`); only the language is consulted.
     */
    public static function category(?string $locale, int|float $n): string
    {
        $parts = preg_split('/[:_\-]/', (string) $locale);
        $lang = strtolower($parts[0] ?? '');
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

    /**
     * Expand ICU plural blocks; malformed blocks or a non-numeric variable leave
     * the text verbatim. Byte offsets are safe on UTF-8: `{`, `}` and ASCII
     * whitespace never occur inside a multi-byte sequence.
     *
     * @param array<string|int, mixed> $variables
     */
    public static function format(string $text, array $variables, ?string $locale): string
    {
        if (!str_contains($text, 'plural')) return $text;
        $out = '';
        $last = 0;
        $pos = 0;
        while (preg_match(self::HEAD, $text, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $start = $m[0][1];
            $headEnd = $start + strlen($m[0][0]);
            $pos = $headEnd;
            $blockEnd = self::balancedEnd($text, $start);
            $v = $variables[$m[1][0]] ?? null;
            if ($blockEnd === null || !(is_int($v) || (is_float($v) && is_finite($v)))) continue;

            $branches = self::parseBranches(substr($text, $headEnd, $blockEnd - 1 - $headEnd));
            if ($branches === null) continue;

            $chosen = $branches['=' . self::fmtNum($v)]
                ?? $branches[self::category($locale, $v)]
                ?? $branches['other']
                ?? null;
            if ($chosen === null) continue;

            $out .= substr($text, $last, $start - $last)
                . str_replace('#', self::fmtNum($v), self::format($chosen, $variables, $locale));
            $last = $pos = $blockEnd;
        }
        return $last === 0 ? $text : $out . substr($text, $last);
    }

    /** `5.0` renders as `5`, like Ruby's fmt_num and JS's String(5). */
    public static function fmtNum(int|float $v): string
    {
        if (is_float($v) && $v == floor($v) && abs($v) < PHP_INT_MAX) return (string) (int) $v;
        return (string) $v;
    }

    /** Index just past the `}` closing the `{` at $open, or null. */
    private static function balancedEnd(string $s, int $open): ?int
    {
        $depth = 0;
        $len = strlen($s);
        for ($i = $open; $i < $len; $i++) {
            if ($s[$i] === '{') {
                $depth++;
            } elseif ($s[$i] === '}') {
                $depth--;
                if ($depth === 0) return $i + 1;
            }
        }
        return null;
    }

    /** @return array<string, string>|null */
    private static function parseBranches(string $spec): ?array
    {
        $branches = [];
        $i = 0;
        $len = strlen($spec);
        while (true) {
            while ($i < $len && ctype_space($spec[$i])) $i++;
            if ($i >= $len) break;
            $selStart = $i;
            while ($i < $len && $spec[$i] !== '{' && !ctype_space($spec[$i])) $i++;
            $selector = substr($spec, $selStart, $i - $selStart);
            while ($i < $len && ctype_space($spec[$i])) $i++;
            if ($selector === '' || $i >= $len || $spec[$i] !== '{') return null;
            $close = self::balancedEnd($spec, $i);
            if ($close === null) return null;
            $branches[$selector] = substr($spec, $i + 1, $close - 1 - ($i + 1));
            $i = $close;
        }
        return $branches;
    }
}

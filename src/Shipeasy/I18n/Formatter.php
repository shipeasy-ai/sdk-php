<?php

declare(strict_types=1);

namespace Shipeasy\I18n;

/**
 * Locale-bound formatters — what `Shipeasy\i18nFormat()` returns. The PHP twin
 * of sdk-ts's `i18n.format` (`client/i18n-format.ts`): copy rendered in Russian
 * must come with Russian dates, numbers and lists, not the server's locale.
 * (shipeasy #743)
 *
 * Locale data comes from ext-intl when it is loaded (NumberFormatter,
 * IntlDateFormatter + IntlDatePatternGenerator, IntlListFormatter on PHP 8.5+,
 * and ICU's own CLDR "fields" bundle for relative time — PHP has no binding for
 * ICU's RelativeDateTimeFormatter). intl is optional for this package, so every
 * method also has a locale-neutral fallback: ISO dates, `1,234.5` numbers,
 * `EUR 10.00` money, English relative time. Lists keep a small CLDR table so
 * "a, b и c" works even without intl.
 *
 * NEVER throws: a malformed locale formats in English, an unparseable
 * date renders "Invalid Date" (what sdk-ts / `Date#toLocaleString` return), a
 * bad currency code falls back to `CODE amount` — so one bad value in a table
 * cell can't take a whole render down.
 *
 * Dates: a DateTimeInterface (formatted in ITS OWN time zone unless
 * `timeZone` is passed — the PHP idiom, a JS Date has no zone), an int/float
 * Unix timestamp in SECONDS (PHP's `time()` unit; formatted in
 * date_default_timezone_get()), or a string `new DateTimeImmutable()` accepts.
 */
final class Formatter
{
    public const INVALID_DATE = 'Invalid Date';

    private const LOCALE_TAG = '/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})*$/';

    /** Largest unit first; a date distance is shown in the first unit it reaches one of. */
    private const RELATIVE_UNITS = [
        'year' => 365 * 24 * 3600 * 1000,
        'month' => 30 * 24 * 3600 * 1000,
        'week' => 7 * 24 * 3600 * 1000,
        'day' => 24 * 3600 * 1000,
        'hour' => 3600 * 1000,
        'minute' => 60 * 1000,
        'second' => 1000,
    ];

    private const UNITS = ['year', 'quarter', 'month', 'week', 'day', 'hour', 'minute', 'second'];

    /**
     * CLDR list separators — [pair, middle, end] — per language, generated from
     * Intl.ListFormat (same CLDR as ICU). Used when IntlListFormatter (PHP 8.5+)
     * is unavailable; any other language joins the English way.
     */
    private const LISTS = [
        'en' => ['and' => [' and ', ', ', ', and '], 'or' => [' or ', ', ', ', or ']],
        'de' => ['and' => [' und ', ', ', ' und '], 'or' => [' oder ', ', ', ' oder ']],
        'nl' => ['and' => [' en ', ', ', ' en '], 'or' => [' of ', ', ', ' of ']],
        'sv' => ['and' => [' och ', ', ', ' och '], 'or' => [' eller ', ', ', ' eller ']],
        'da' => ['and' => [' og ', ', ', ' og '], 'or' => [' eller ', ', ', ' eller ']],
        'nb' => ['and' => [' og ', ', ', ' og '], 'or' => [' eller ', ', ', ' eller ']],
        'no' => ['and' => [' og ', ', ', ' og '], 'or' => [' eller ', ', ', ' eller ']],
        'fi' => ['and' => [' ja ', ', ', ' ja '], 'or' => [' tai ', ', ', ' tai ']],
        'et' => ['and' => [' ja ', ', ', ' ja '], 'or' => [' või ', ', ', ' või ']],
        'it' => ['and' => [' e ', ', ', ' e '], 'or' => [' o ', ', ', ' o ']],
        'es' => ['and' => [' y ', ', ', ' y '], 'or' => [' o ', ', ', ' o ']],
        'ca' => ['and' => [' i ', ', ', ' i '], 'or' => [' o ', ', ', ' o ']],
        'el' => ['and' => [' και ', ', ', ' και '], 'or' => [' ή ', ', ', ' ή ']],
        'hu' => ['and' => [' és ', ', ', ' és '], 'or' => [' vagy ', ', ', ' vagy ']],
        'tr' => ['and' => [' ve ', ', ', ' ve '], 'or' => [' veya ', ', ', ' veya ']],
        'bg' => ['and' => [' и ', ', ', ' и '], 'or' => [' или ', ', ', ' или ']],
        'he' => ['and' => [' ו-', ', ', ' ו-'], 'or' => [' או ', ', ', ' או ']],
        'fr' => ['and' => [' et ', ', ', ' et '], 'or' => [' ou ', ', ', ' ou ']],
        'pt' => ['and' => [' e ', ', ', ' e '], 'or' => [' ou ', ', ', ' ou ']],
        'ru' => ['and' => [' и ', ', ', ' и '], 'or' => [' или ', ', ', ' или ']],
        'uk' => ['and' => [' і ', ', ', ' і '], 'or' => [' або ', ', ', ' або ']],
        'be' => ['and' => [' і ', ', ', ' і '], 'or' => [' ці ', ', ', ' ці ']],
        'pl' => ['and' => [' i ', ', ', ' i '], 'or' => [' lub ', ', ', ' lub ']],
        'cs' => ['and' => [' a ', ', ', ' a '], 'or' => [' nebo ', ', ', ' nebo ']],
        'sk' => ['and' => [' a ', ', ', ' a '], 'or' => [' alebo ', ', ', ' alebo ']],
        'ar' => ['and' => [' و', ' و', ' و'], 'or' => [' أو ', ' أو ', ' أو ']],
        'ja' => ['and' => ['、', '、', '、'], 'or' => ['または', '、', '、または']],
        'zh' => ['and' => ['和', '、', '和'], 'or' => ['或', '、', '或']],
        'ko' => ['and' => [' 및 ', ', ', ' 및 '], 'or' => [' 또는 ', ', ', ' 또는 ']],
        'vi' => ['and' => [' và ', ', ', ' và '], 'or' => [' hoặc ', ', ', ' hoặc ']],
        'th' => ['and' => ['และ', ' ', ' และ'], 'or' => [' หรือ ', ', ', ' หรือ ']],
        'id' => ['and' => [' dan ', ', ', ', dan '], 'or' => [' atau ', ', ', ', atau ']],
        'ms' => ['and' => [' dan ', ', ', ' dan '], 'or' => [' atau ', ', ', ', atau ']],
    ];

    /** ISO 4217 codes with no minor unit (the fallback's default fraction digits). */
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF',
        'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    private string $locale;
    private bool $intl;

    /**
     * Formatter construction is the expensive part of ICU and call sites format
     * in loops (table cells), so reuse one per (kind, options) for this locale.
     *
     * @var array<string, object>
     */
    private array $cache = [];

    /**
     * @param string $locale BCP 47 tag (`ru`, `pt-BR`). A malformed tag formats
     *        in English.
     * @param bool|null $useIntl Force the ext-intl path on/off; null ⇒ use it when
     *        loaded. false is how the locale-neutral fallback is tested.
     */
    public function __construct(string $locale = 'en', ?bool $useIntl = null)
    {
        $this->intl = ($useIntl ?? true) && extension_loaded('intl');
        // A malformed tag would make ICU throw (ValueError) on every call; English
        // is the deterministic choice (ICU's process default is often en_US_POSIX,
        // which drops digit grouping).
        if (preg_match(self::LOCALE_TAG, $locale) !== 1) $locale = 'en';
        $this->locale = $locale;
    }

    /** The BCP 47 locale this formatter is bound to. */
    public function locale(): string
    {
        return $this->locale;
    }

    /**
     * A date in the locale. Default: the locale's short numeric date
     * (`12/11/2026` in en, `11.12.2026` in ru).
     *
     * @param array<string, mixed> $options Intl.DateTimeFormat-style: `dateStyle` /
     *        `timeStyle` ('full'|'long'|'medium'|'short'), or fields `weekday`,
     *        `era`, `year`, `month`, `day`, `hour`, `minute`, `second`,
     *        `fractionalSecondDigits`, `timeZoneName`, `hour12`, `hourCycle`;
     *        plus `timeZone` (IANA name).
     */
    public function date(mixed $value, array $options = []): string
    {
        return $this->dateTime($value, $options);
    }

    /**
     * Time of day in the locale. Default fields `hour: numeric, minute: 2-digit`
     * (`12:00 PM` / `12:00`); options that only set e.g. `timeZone` still mean
     * "the time".
     *
     * @param array<string, mixed> $options See {@see date()}.
     */
    public function time(mixed $value, array $options = []): string
    {
        $picksFields = false;
        foreach (['timeStyle', 'dateStyle', 'hour', 'minute', 'second', 'fractionalSecondDigits'] as $k) {
            if (isset($options[$k])) $picksFields = true;
        }
        return $this->dateTime($value, $picksFields ? $options : ['hour' => 'numeric', 'minute' => '2-digit'] + $options);
    }

    /**
     * A number in the locale (`1 234 567,5` in ru).
     *
     * @param array<string, mixed> $options Intl.NumberFormat-style: `style`
     *        ('decimal'|'percent'|'currency'), `currency`, `minimumFractionDigits`,
     *        `maximumFractionDigits`, `minimumIntegerDigits`, `useGrouping` (bool).
     */
    public function number(mixed $value, array $options = []): string
    {
        $n = self::toNumber($value);
        if ($n === null) return 'NaN';
        try {
            if ($this->intl) {
                $out = $this->intlNumber($n, $options);
                if ($out !== null) return $out;
            }
        } catch (\Throwable) {
            // fall through to the locale-neutral rendering
        }
        return self::plainNumber($n, $options);
    }

    /**
     * A money amount in the locale: `currency(10, 'EUR')` → `10,00 €` in ru.
     *
     * @param string $currency ISO 4217 code.
     * @param array<string, mixed> $options See {@see number()}.
     */
    public function currency(mixed $value, string $currency, array $options = []): string
    {
        return $this->number($value, ['style' => 'currency', 'currency' => $currency] + $options);
    }

    /**
     * A list in the locale. Default `type: conjunction` — "a, b, and c" in en,
     * "a, b и c" in ru.
     *
     * @param iterable<mixed> $items
     * @param array<string, mixed> $options `type` ('conjunction'|'disjunction'|'unit'),
     *        `style` ('long'|'short'|'narrow').
     */
    public function list(iterable $items, array $options = []): string
    {
        try {
            $strs = [];
            foreach ($items as $item) {
                $strs[] = self::str($item);
            }
            $type = (string) ($options['type'] ?? 'conjunction');
            $style = (string) ($options['style'] ?? 'long');
            if ($this->intl && class_exists(\IntlListFormatter::class)) {
                try {
                    $fmt = $this->cached("list|$type|$style", function () use ($type, $style) {
                        return new \IntlListFormatter(
                            $this->locale,
                            match ($type) {
                                'disjunction' => \IntlListFormatter::TYPE_OR,
                                'unit' => \IntlListFormatter::TYPE_UNITS,
                                default => \IntlListFormatter::TYPE_AND,
                            },
                            match ($style) {
                                'short' => \IntlListFormatter::WIDTH_SHORT,
                                'narrow' => \IntlListFormatter::WIDTH_NARROW,
                                default => \IntlListFormatter::WIDTH_WIDE,
                            },
                        );
                    });
                    $out = $fmt->format($strs);
                    if (is_string($out)) return $out;
                } catch (\Throwable) {
                    // fall through to the CLDR table
                }
            }
            return $this->tableList($strs, $type);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * "3 days ago" / "in 2 hours" / "yesterday" in the locale. Pass a date (the
     * unit is picked from its distance to `now`) or an amount with
     * `['unit' => 'day']`. Default `numeric: auto`, so a day back reads
     * "yesterday".
     *
     * @param array<string, mixed> $options `unit` (year|quarter|month|week|day|
     *        hour|minute|second, plural accepted), `now` (reference instant for a
     *        date value; default the current time), `numeric` ('auto'|'always'),
     *        `style` ('long'|'short'|'narrow').
     */
    public function relative(mixed $value, array $options = []): string
    {
        try {
            $numericAuto = ($options['numeric'] ?? 'auto') !== 'always';
            $style = (string) ($options['style'] ?? 'long');
            if (isset($options['unit'])) {
                $unit = rtrim(strtolower((string) $options['unit']), 's');
                $amount = self::toNumber($value);
                if ($amount === null || !is_finite($amount) || !in_array($unit, self::UNITS, true)) {
                    return self::INVALID_DATE;
                }
                return $this->formatRelative((float) $amount, $unit, $numericAuto, $style);
            }
            $target = self::toDate($value);
            $ref = array_key_exists('now', $options) && $options['now'] !== null
                ? self::toDate($options['now'])
                : new \DateTimeImmutable();
            if ($target === null || $ref === null) return self::INVALID_DATE;
            $diff = self::epochMs($target) - self::epochMs($ref);
            foreach (self::RELATIVE_UNITS as $unit => $ms) {
                if (abs($diff) >= $ms || $unit === 'second') {
                    return $this->formatRelative(self::jsRound($diff / $ms), $unit, $numericAuto, $style);
                }
            }
            return $this->formatRelative(0.0, 'second', $numericAuto, $style);
        } catch (\Throwable) {
            return self::INVALID_DATE;
        }
    }

    // ---- dates ----------------------------------------------------------

    /** @param array<string, mixed> $o */
    private function dateTime(mixed $value, array $o): string
    {
        try {
            $d = self::toDate($value);
            if ($d === null) return self::INVALID_DATE;
            $tz = $d->getTimezone();
            if (isset($o['timeZone']) && is_string($o['timeZone'])) {
                try {
                    $tz = new \DateTimeZone($o['timeZone']);
                } catch (\Throwable) {
                    // unknown zone: keep the value's own
                }
            }
            $d = $d->setTimezone($tz);
            if ($this->intl) {
                try {
                    $out = $this->intlDate($d, $o, $tz);
                    if ($out !== null) return $out;
                } catch (\Throwable) {
                    // fall through to ISO
                }
            }
            return self::plainDate($d, $o);
        } catch (\Throwable) {
            return self::INVALID_DATE;
        }
    }

    /** @param array<string, mixed> $o */
    private function intlDate(\DateTimeImmutable $d, array $o, \DateTimeZone $tz): ?string
    {
        $styles = [
            'full' => \IntlDateFormatter::FULL,
            'long' => \IntlDateFormatter::LONG,
            'medium' => \IntlDateFormatter::MEDIUM,
            'short' => \IntlDateFormatter::SHORT,
        ];
        $ds = $styles[$o['dateStyle'] ?? ''] ?? null;
        $ts = $styles[$o['timeStyle'] ?? ''] ?? null;
        $itz = \IntlTimeZone::fromDateTimeZone($tz) ?: 'UTC';
        if ($ds !== null || $ts !== null) {
            $fmt = new \IntlDateFormatter(
                $this->locale,
                $ds ?? \IntlDateFormatter::NONE,
                $ts ?? \IntlDateFormatter::NONE,
                $itz,
                \IntlDateFormatter::GREGORIAN,
            );
        } else {
            $skeleton = self::skeleton($o);
            $gen = $this->cached('dtpg', fn () => new \IntlDatePatternGenerator($this->locale));
            $pattern = $gen->getBestPattern($skeleton);
            if (!is_string($pattern) || $pattern === '') return null;
            $fmt = new \IntlDateFormatter(
                $this->locale,
                \IntlDateFormatter::NONE,
                \IntlDateFormatter::NONE,
                $itz,
                \IntlDateFormatter::GREGORIAN,
                $pattern,
            );
        }
        $out = $fmt->format($d);
        return is_string($out) ? $out : null;
    }

    /**
     * ICU skeleton for Intl.DateTimeFormat-style field options. No field at all
     * means the default numeric date (year/month/day), as in JS.
     *
     * @param array<string, mixed> $o
     */
    private static function skeleton(array $o): string
    {
        $textual = ['short' => 3, 'long' => 4, 'narrow' => 5];
        $s = '';
        if (isset($o['era'])) $s .= ['short' => 'G', 'long' => 'GGGG', 'narrow' => 'GGGGG'][$o['era']] ?? 'G';
        if (isset($o['year'])) $s .= $o['year'] === '2-digit' ? 'yy' : 'y';
        if (isset($o['month'])) {
            $s .= match ($o['month']) {
                '2-digit' => 'MM',
                'short' => 'MMM',
                'long' => 'MMMM',
                'narrow' => 'MMMMM',
                default => 'M',
            };
        }
        if (isset($o['weekday'])) $s .= str_repeat('E', $textual[$o['weekday']] ?? 3);
        if (isset($o['day'])) $s .= $o['day'] === '2-digit' ? 'dd' : 'd';
        if (isset($o['hour'])) {
            $c = 'j'; // the locale's preferred hour cycle
            if (isset($o['hour12'])) {
                $c = $o['hour12'] ? 'h' : 'H';
            } elseif (isset($o['hourCycle'])) {
                $c = ['h11' => 'K', 'h12' => 'h', 'h23' => 'H', 'h24' => 'k'][$o['hourCycle']] ?? 'j';
            }
            $s .= $o['hour'] === '2-digit' ? $c . $c : $c;
        }
        if (isset($o['minute'])) $s .= $o['minute'] === '2-digit' ? 'mm' : 'm';
        if (isset($o['second'])) $s .= $o['second'] === '2-digit' ? 'ss' : 's';
        if (isset($o['fractionalSecondDigits'])) {
            $s .= str_repeat('S', max(1, min(3, (int) $o['fractionalSecondDigits'])));
        }
        // Only a zone name and no field: JS still prints the default date.
        if ($s === '') $s = 'yMd';
        if (isset($o['timeZoneName'])) {
            $s .= [
                'short' => 'z', 'long' => 'zzzz', 'shortOffset' => 'O',
                'longOffset' => 'OOOO', 'shortGeneric' => 'v', 'longGeneric' => 'vvvv',
            ][$o['timeZoneName']] ?? 'z';
        }
        return $s;
    }

    /**
     * Locale-neutral date: ISO `Y-m-d`, `H:i` for times.
     *
     * @param array<string, mixed> $o
     */
    private static function plainDate(\DateTimeImmutable $d, array $o): string
    {
        $hasDate = isset($o['dateStyle']) || isset($o['year']) || isset($o['month'])
            || isset($o['day']) || isset($o['weekday']);
        $hasTime = isset($o['timeStyle']) || isset($o['hour']) || isset($o['minute']) || isset($o['second']);
        if (!$hasDate && !$hasTime) $hasDate = true;
        $parts = [];
        if ($hasDate) {
            $parts[] = (isset($o['weekday']) || ($o['dateStyle'] ?? '') === 'full' ? 'D ' : '') . 'Y-m-d';
        }
        if ($hasTime) {
            $seconds = isset($o['second']) || in_array($o['timeStyle'] ?? '', ['medium', 'long', 'full'], true);
            $zone = isset($o['timeZoneName']) || in_array($o['timeStyle'] ?? '', ['long', 'full'], true);
            $parts[] = 'H:i' . ($seconds ? ':s' : '') . ($zone ? ' T' : '');
        }
        return $d->format(implode(' ', $parts));
    }

    // ---- numbers --------------------------------------------------------

    /** @param array<string, mixed> $o */
    private function intlNumber(int|float $n, array $o): ?string
    {
        $style = (string) ($o['style'] ?? 'decimal');
        $code = strtoupper((string) ($o['currency'] ?? ''));
        if ($style === 'currency' && preg_match('/^[A-Z]{3}$/', $code) !== 1) return null;
        $key = 'num|' . json_encode($o);
        $fmt = $this->cached($key, function () use ($style, $o) {
            $f = new \NumberFormatter($this->locale, match ($style) {
                'percent' => \NumberFormatter::PERCENT,
                'currency' => \NumberFormatter::CURRENCY,
                default => \NumberFormatter::DECIMAL,
            });
            // Intl.NumberFormat rounds half away from zero (`halfExpand`); ICU's
            // default is half-even, which would render 2.5 as "2" where sdk-ts says "3".
            $f->setAttribute(\NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP);
            if (isset($o['minimumIntegerDigits'])) {
                $f->setAttribute(\NumberFormatter::MIN_INTEGER_DIGITS, (int) $o['minimumIntegerDigits']);
            }
            if (isset($o['maximumFractionDigits'])) {
                $f->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, (int) $o['maximumFractionDigits']);
            }
            if (isset($o['minimumFractionDigits'])) {
                $f->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, (int) $o['minimumFractionDigits']);
            }
            if (array_key_exists('useGrouping', $o) && !$o['useGrouping']) {
                $f->setAttribute(\NumberFormatter::GROUPING_USED, 0);
            }
            return $f;
        });
        $out = $style === 'currency' ? $fmt->formatCurrency((float) $n, $code) : $fmt->format($n);
        return is_string($out) && $out !== '' ? $out : null;
    }

    /**
     * Locale-neutral number: `1,234,567.5`, `12%`, `EUR 10.00`.
     *
     * @param array<string, mixed> $o
     */
    private static function plainNumber(int|float $n, array $o): string
    {
        if (is_float($n) && is_nan($n)) return 'NaN';
        if (is_float($n) && is_infinite($n)) return $n < 0 ? '-∞' : '∞';
        $style = (string) ($o['style'] ?? 'decimal');
        $code = strtoupper((string) ($o['currency'] ?? ''));
        $defaultDigits = match ($style) {
            'percent' => 0,
            'currency' => in_array($code, self::ZERO_DECIMAL_CURRENCIES, true) ? 0 : 2,
            default => 3,
        };
        $min = isset($o['minimumFractionDigits'])
            ? max(0, (int) $o['minimumFractionDigits'])
            : ($style === 'currency' ? $defaultDigits : 0);
        $max = isset($o['maximumFractionDigits'])
            ? max($min, (int) $o['maximumFractionDigits'])
            : max($min, $defaultDigits);
        if ($style === 'percent') $n *= 100;
        $grouping = !array_key_exists('useGrouping', $o) || (bool) $o['useGrouping'];
        $s = number_format(abs((float) $n), $max, '.', $grouping ? ',' : '');
        if ($max > $min && str_contains($s, '.')) {
            [$int, $frac] = explode('.', $s);
            $frac = rtrim($frac, '0');
            if (strlen($frac) < $min) $frac = str_pad($frac, $min, '0');
            $s = $frac === '' ? $int : "$int.$frac";
        }
        if (isset($o['minimumIntegerDigits'])) {
            $want = (int) $o['minimumIntegerDigits'];
            $int = explode('.', $s)[0];
            $digits = strlen(str_replace(',', '', $int));
            if ($digits < $want) $s = str_repeat('0', $want - $digits) . $s;
        }
        $neg = $n < 0 && trim($s, '0.,') !== '';
        $s = ($neg ? '-' : '') . $s;
        return match ($style) {
            'percent' => "$s%",
            'currency' => trim("$code $s"),
            default => $s,
        };
    }

    // ---- lists ----------------------------------------------------------

    /** @param array<int, string> $items */
    private function tableList(array $items, string $type): string
    {
        $n = count($items);
        if ($n === 0) return '';
        if ($n === 1) return $items[0];
        if ($type === 'unit') return implode(', ', $items);
        $lang = strtolower(preg_split('/[-_]/', $this->locale)[0] ?? 'en');
        [$pair, $middle, $end] = (self::LISTS[$lang] ?? self::LISTS['en'])[$type === 'disjunction' ? 'or' : 'and'];
        if ($n === 2) return $items[0] . $pair . $items[1];
        return implode($middle, array_slice($items, 0, $n - 1)) . $end . $items[$n - 1];
    }

    // ---- relative time --------------------------------------------------

    private function formatRelative(float $amount, string $unit, bool $numericAuto, string $style): string
    {
        if ($amount == 0) $amount = 0.0; // fold -0 into 0, as Intl does for "now"
        if ($this->intl) {
            try {
                $out = $this->intlRelative($amount, $unit, $numericAuto, $style);
                if ($out !== null) return $out;
            } catch (\Throwable) {
                // fall through to English
            }
        }
        return self::plainRelative($amount, $unit, $numericAuto);
    }

    /**
     * Relative time from ICU's own CLDR "fields" data — PHP has no binding for
     * ICU's RelativeDateTimeFormatter, but the locale data it reads ships in
     * every intl build and ResourceBundle can read it.
     */
    private function intlRelative(float $amount, string $unit, bool $numericAuto, string $style): ?string
    {
        $fields = $this->cached('fields', function () {
            $rb = \ResourceBundle::create($this->locale, null, true);
            return $rb instanceof \ResourceBundle ? ($rb['fields'] ?? null) : null;
        });
        if (!$fields instanceof \ResourceBundle) return null;
        $keys = match ($style) {
            'narrow' => ["$unit-narrow", "$unit-short", $unit],
            'short' => ["$unit-short", $unit],
            default => [$unit],
        };
        $isInt = $amount == floor($amount);
        $abs = abs($amount);
        $number = $this->number($abs);
        $category = (string) \MessageFormatter::formatMessage(
            $this->locale,
            '{0,plural,zero{zero} one{one} two{two} few{few} many{many} other{other}}',
            [$abs],
        );
        foreach ($keys as $key) {
            $field = $fields[$key] ?? null;
            if (!$field instanceof \ResourceBundle) continue;
            if ($numericAuto && $isInt) {
                $rel = $field['relative'] ?? null;
                $word = $rel instanceof \ResourceBundle ? ($rel[(string) (int) $amount] ?? null) : null;
                if (is_string($word) && $word !== '') return $word;
            }
            $rt = $field['relativeTime'] ?? null;
            $dir = $rt instanceof \ResourceBundle ? ($rt[$amount < 0 ? 'past' : 'future'] ?? null) : null;
            if (!$dir instanceof \ResourceBundle) continue;
            $pattern = $dir[$category] ?? $dir['other'] ?? null;
            if (is_string($pattern) && $pattern !== '') return str_replace('{0}', $number, $pattern);
        }
        return null;
    }

    /** English relative time — the fallback when ICU data is unavailable. */
    private static function plainRelative(float $amount, string $unit, bool $numericAuto): string
    {
        if ($numericAuto && $amount == floor($amount)) {
            $words = [
                'year' => ['last year', 'this year', 'next year'],
                'quarter' => ['last quarter', 'this quarter', 'next quarter'],
                'month' => ['last month', 'this month', 'next month'],
                'week' => ['last week', 'this week', 'next week'],
                'day' => ['yesterday', 'today', 'tomorrow'],
                'hour' => [null, 'this hour', null],
                'minute' => [null, 'this minute', null],
                'second' => [null, 'now', null],
            ];
            $i = (int) $amount + 1;
            if ($i >= 0 && $i <= 2 && isset($words[$unit][$i])) return $words[$unit][$i];
        }
        $abs = abs($amount);
        $n = self::plainNumber($abs, []);
        $label = $unit . ($abs == 1 ? '' : 's');
        return $amount < 0 ? "$n $label ago" : "in $n $label";
    }

    // ---- helpers --------------------------------------------------------

    /**
     * @template T of object
     * @param callable(): T $make
     * @return T
     */
    private function cached(string $key, callable $make): mixed
    {
        if (!array_key_exists($key, $this->cache)) {
            // Bounded so a caller passing ever-changing options can't grow it forever.
            if (count($this->cache) >= 100) $this->cache = [];
            $this->cache[$key] = $make();
        }
        return $this->cache[$key];
    }

    private static function toDate(mixed $value): ?\DateTimeImmutable
    {
        try {
            if ($value instanceof \DateTimeInterface) {
                return \DateTimeImmutable::createFromInterface($value);
            }
            if (is_int($value) || is_float($value)) {
                if (!is_finite((float) $value)) return null;
                $sec = (int) floor($value);
                $usec = (int) round(($value - $sec) * 1e6);
                $d = new \DateTimeImmutable('@' . $sec);
                if ($usec > 0 && $usec < 1000000) $d = $d->modify("+$usec microseconds") ?: $d;
                return $d->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            }
            if (is_string($value) && trim($value) !== '') {
                return new \DateTimeImmutable($value);
            }
        } catch (\Throwable) {
            // unparseable
        }
        return null;
    }

    private static function epochMs(\DateTimeImmutable $d): float
    {
        return $d->getTimestamp() * 1000.0 + ((int) $d->format('u')) / 1000.0;
    }

    /** JS Math.round: halves round toward +∞ (PHP's round() goes away from zero). */
    private static function jsRound(float $x): float
    {
        $r = floor($x + 0.5);
        return $r == 0 ? 0.0 : $r;
    }

    private static function toNumber(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) return $value;
        if (is_bool($value)) return (int) $value;
        if (is_string($value) && is_numeric(trim($value))) return trim($value) + 0;
        return null;
    }

    private static function str(mixed $v): string
    {
        if (is_string($v)) return $v;
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_scalar($v)) return (string) $v;
        if ($v instanceof \Stringable) return (string) $v;
        if ($v === null) return '';
        $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '';
    }
}

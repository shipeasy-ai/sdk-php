<?php

declare(strict_types=1);

namespace Shipeasy\I18n;

/**
 * Message formatting for {@see \Shipeasy\Engine::t()} — the ICU MessageFormat
 * subset every Shipeasy renderer implements identically: sdk-ts's `i18n.t()`
 * (`src/client/i18n-message.ts`), the CDN loader's `window.i18n.t` and the
 * server SDKs. The cross-renderer contract is the golden vectors in
 * `tests/fixtures/i18n-message-vectors.json` (vendored byte-for-byte from the
 * shipeasy monorepo's packages/core/src/i18n/__fixtures__/ — never edit the copy).
 *
 *   {{name}}                         legacy interpolation (the value as text)
 *   {name}                           ICU simple argument (the value as text)
 *   {n, number}                      locale number; styles: integer, percent
 *   {d, date} / {d, time}            locale date / time of day; styles:
 *                                    short, medium, long, full
 *   {n, plural, [offset:k] =0 {…} one {…} other {…}}
 *   {n, selectordinal, one {#st} two {#nd} few {#rd} other {#th}}
 *   {g, select, female {…} male {…} other {…}}
 *   #                                inside a plural/selectordinal branch: the
 *                                    number (minus offset), locale-formatted
 *
 * Branch bodies are messages themselves, so blocks nest. Variable VALUES are
 * never parsed — a value containing braces renders as-is.
 *
 * Never throws. An argument whose variable is missing (null/absent), whose value
 * can't be formatted, or whose block doesn't parse (unbalanced braces, unknown
 * type, no matching branch and no `other`) renders as its own source text,
 * verbatim. Braces that don't open an argument (`{"a":1}`, a lone `{`) are
 * literal text. There is no apostrophe quoting.
 *
 * Numbers and dates go through {@see Formatter} (ext-intl when loaded, its
 * locale-neutral fallback otherwise); plural categories come from
 * {@see Plurals}' built-in CLDR tables, so branch choice never depends on intl.
 *
 * Byte offsets are safe on UTF-8: `{`, `}`, `#` and ASCII whitespace never
 * occur inside a multi-byte sequence.
 *
 * @internal Use Shipeasy\t(); this class is public for tests.
 */
final class Message
{
    private const LOCALE_TAG = '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D';
    // `{{name}}` at the cursor.
    private const LEGACY_ARG = '/\G\{\{([A-Za-z0-9_]+)\}\}/';
    // The head of an argument: `name`, optionally `, type`, optionally `, rest`.
    private const ARG_HEAD = '/^\s*([A-Za-z0-9_]+)\s*(?:,\s*([A-Za-z0-9_]+)\s*(?:,([\s\S]*))?)?$/D';
    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?)?$/Di';
    private const DATE_STYLES = ['short', 'medium', 'long', 'full'];
    private const WS = " \t\n\r\v\f";

    /** @var array<string|int, mixed> */
    private array $vars;
    private string $locale;
    private ?bool $useIntl;
    private ?Formatter $fmt = null;

    /** @param array<string|int, mixed> $vars */
    private function __construct(array $vars, string $locale, ?bool $useIntl)
    {
        $this->vars = $vars;
        $this->locale = $locale;
        $this->useIntl = $useIntl;
    }

    /**
     * Format one message: interpolate `{{name}}` / `{name}` and expand ICU
     * number/date/time/plural/selectordinal/select arguments for $locale (a BCP
     * 47 tag or a `<locale>:<env>` profile name).
     *
     * @param array<string|int, mixed> $variables
     * @param bool|null $useIntl Forwarded to {@see Formatter}; false is how the
     *        locale-neutral path is tested.
     */
    public static function format(string $message, array $variables, ?string $locale, ?bool $useIntl = null): string
    {
        if (!str_contains($message, '{')) return $message;
        try {
            return (new self($variables, self::locale($locale), $useIntl))->render($message, null);
        } catch (\Throwable) {
            return $message;
        }
    }

    /** `ru:prod` → `ru`; a missing or malformed tag → `en`. */
    public static function locale(?string $locale): string
    {
        $head = explode(':', (string) $locale)[0];
        return preg_match(self::LOCALE_TAG, $head) === 1 ? $head : 'en';
    }

    /**
     * A value as text — JS `String(value)` for the types a message variable
     * takes: `5.0` is `5`, booleans are `true`/`false`, arrays are JSON.
     */
    public static function str(mixed $v): string
    {
        if (is_string($v)) return $v;
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_int($v)) return (string) $v;
        if (is_float($v)) return self::numStr($v);
        if ($v instanceof \Stringable) return (string) $v;
        if ($v === null) return '';
        $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '';
    }

    private function render(string $s, ?string $pound): string
    {
        $out = '';
        $i = 0;
        $len = strlen($s);
        while ($i < $len) {
            $ch = $s[$i];
            if ($ch === '#' && $pound !== null) {
                $out .= $pound;
                $i++;
                continue;
            }
            if ($ch !== '{') {
                // Copy the run of plain text up to the next special character.
                $j = $i + strcspn($s, $pound !== null ? '{#' : '{', $i + 1) + 1;
                $out .= substr($s, $i, $j - $i);
                $i = $j;
                continue;
            }
            if (preg_match(self::LEGACY_ARG, $s, $m, 0, $i) === 1) {
                $v = $this->vars[$m[1]] ?? null;
                $out .= $v === null ? $m[0] : self::str($v);
                $i += strlen($m[0]);
                continue;
            }
            $end = self::closingBrace($s, $i);
            $rendered = $end !== null
                ? $this->renderArg(substr($s, $i + 1, $end - $i - 2), substr($s, $i, $end - $i), $pound)
                : null;
            if ($rendered !== null) {
                $out .= $rendered;
                $i = $end;
            } else {
                $out .= '{';
                $i++;
            }
        }
        return $out;
    }

    /** null ⇒ not an argument: the caller treats the `{` as text. */
    private function renderArg(string $body, string $source, ?string $pound): ?string
    {
        if (preg_match(self::ARG_HEAD, $body, $head, PREG_UNMATCHED_AS_NULL) !== 1) return null;
        $name = $head[1];
        $type = $head[2] ?? null;
        $rest = $head[3] ?? null;
        $v = $this->vars[$name] ?? null;
        if ($v === null) return $source;
        $style = trim((string) $rest, self::WS);
        switch ($type) {
            case null:
                return self::str($v);
            case 'number':
                $n = self::toNumber($v);
                if ($n === null) return $source;
                $opts = match ($style) {
                    'integer' => ['maximumFractionDigits' => 0],
                    'percent' => ['style' => 'percent'],
                    default => [],
                };
                return $this->fmt()->number($n, $opts);
            case 'date':
            case 'time':
                $d = self::toDate($v);
                if ($d === null) return $source;
                $styled = in_array($style, self::DATE_STYLES, true);
                $out = $type === 'date'
                    ? $this->fmt()->date($d, $styled ? ['dateStyle' => $style] : [])
                    : $this->fmt()->time($d, $styled ? ['timeStyle' => $style] : []);
                return $out === Formatter::INVALID_DATE ? $source : $out;
            case 'plural':
            case 'selectordinal':
                $n = self::toNumber($v);
                if ($n === null || $rest === null) return $source;
                $parsed = self::parseBranches($rest, $type === 'plural');
                if ($parsed === null) return $source;
                [$branches, $offset] = $parsed;
                $shown = $n - $offset;
                $chosen = $branches['=' . self::numStr($n)]
                    ?? $branches[Plurals::category($this->locale, $shown, $type === 'plural' ? 'cardinal' : 'ordinal')]
                    ?? $branches['other']
                    ?? null;
                if ($chosen === null) return $source;
                return $this->render($chosen, $this->fmt()->number($shown));
            case 'select':
                if ($rest === null) return $source;
                $parsed = self::parseBranches($rest, false);
                if ($parsed === null) return $source;
                $chosen = $parsed[0][self::str($v)] ?? $parsed[0]['other'] ?? null;
                if ($chosen === null) return $source;
                return $this->render($chosen, $pound);
            default:
                return $source;
        }
    }

    private function fmt(): Formatter
    {
        return $this->fmt ??= new Formatter($this->locale, $this->useIntl);
    }

    /**
     * `selector {body}` pairs of a plural/select block plus its offset, or null
     * if malformed. The first branch for a selector wins.
     *
     * @return array{0: array<string, string>, 1: int|float}|null
     */
    private static function parseBranches(string $spec, bool $allowOffset): ?array
    {
        $branches = [];
        $offset = 0;
        $i = 0;
        $len = strlen($spec);
        while ($i < $len) {
            $i += strspn($spec, self::WS, $i);
            if ($i >= $len) break;
            $selStart = $i;
            $i += strcspn($spec, '{' . self::WS, $i);
            $selector = substr($spec, $selStart, $i - $selStart);
            if ($allowOffset && $branches === [] && str_starts_with($selector, 'offset:')) {
                $k = trim(substr($selector, 7), self::WS);
                if ($k === '') {
                    $offset = 0; // JS Number('') is 0
                } elseif (is_numeric($k) && is_finite((float) $k)) {
                    $offset = $k + 0;
                } else {
                    return null;
                }
                continue;
            }
            $i += strspn($spec, self::WS, $i);
            $end = $i < $len && $spec[$i] === '{' ? self::closingBrace($spec, $i) : null;
            if ($selector === '' || $end === null) return null;
            $branches[$selector] ??= substr($spec, $i + 1, $end - $i - 2);
            $i = $end;
        }
        return $branches !== [] ? [$branches, $offset] : null;
    }

    /** Index just past the `}` closing the `{` at $open, or null if unbalanced. */
    private static function closingBrace(string $s, int $open): ?int
    {
        $depth = 0;
        $len = strlen($s);
        for ($i = $open; $i < $len; $i++) {
            $i += strcspn($s, '{}', $i);
            if ($i >= $len) break;
            if ($s[$i] === '{') {
                $depth++;
            } elseif (--$depth === 0) {
                return $i + 1;
            }
        }
        return null;
    }

    /** A finite int/float, or a numeric string (`"2500"`); anything else is null. */
    private static function toNumber(mixed $v): int|float|null
    {
        if (is_int($v)) return $v;
        if (is_float($v)) return is_finite($v) ? $v : null;
        if (is_string($v)) {
            $t = trim($v);
            if ($t !== '' && is_numeric($t)) {
                $n = $t + 0;
                return is_finite((float) $n) ? $n : null;
            }
        }
        return null;
    }

    /**
     * A date the Formatter accepts: a DateTimeInterface, epoch MILLISECONDS (an
     * int/float — the cross-SDK unit; Formatter itself takes seconds), or an
     * ISO-8601 string. Anything else is null.
     */
    private static function toDate(mixed $v): \DateTimeInterface|float|null
    {
        if ($v instanceof \DateTimeInterface) return $v;
        if (is_int($v) || is_float($v)) return is_finite((float) $v) ? $v / 1000 : null;
        if (is_string($v) && preg_match(self::ISO_DATE, trim($v)) === 1) {
            try {
                return new \DateTimeImmutable(trim($v));
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }

    /** JS `String(number)`: `5.0` → `5`, `0.1` → `0.1` (shortest round-trip). */
    private static function numStr(int|float $n): string
    {
        if (is_int($n)) return (string) $n;
        if ($n == floor($n) && abs($n) < 1e15) return (string) (int) $n;
        $json = json_encode($n);
        return is_string($json) ? $json : (string) $n;
    }
}

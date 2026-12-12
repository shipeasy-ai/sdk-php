<?php

declare(strict_types=1);

namespace Shipeasy\Tests;

use PHPUnit\Framework\TestCase;
use Shipeasy\I18n\Formatter;

/**
 * i18nFormat() binds formatting to the profile's locale (shipeasy #743): copy in
 * Russian must come with Russian dates, numbers and lists. Vectors mirror
 * sdk-ts's i18n-format.test.ts. The intl cases run only when ext-intl is
 * loaded; the fallback cases force it off so they run everywhere.
 */
final class I18nFormatTest extends TestCase
{
    private \DateTimeImmutable $d;
    private string $savedTz;

    protected function setUp(): void
    {
        $this->d = new \DateTimeImmutable('2026-12-11T12:00:00Z');
        $this->savedTz = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->savedTz);
    }

    private function intl(string $locale): Formatter
    {
        if (!extension_loaded('intl')) {
            $this->markTestSkipped('ext-intl not loaded');
        }
        return new Formatter($locale, true);
    }

    // ---- with ext-intl ----

    public function testIntlDatesAndTimesInTheLocale(): void
    {
        $ru = $this->intl('ru');
        $this->assertSame('11.12.2026', $ru->date($this->d));
        $this->assertStringContainsString('декабря', $ru->date($this->d, ['dateStyle' => 'full']));
        $this->assertSame('12:00', $ru->time($this->d));
        $this->assertSame('07:00', $ru->time($this->d, ['timeZone' => 'America/New_York']));

        $en = $this->intl('en');
        $this->assertSame('12/11/2026', $en->date($this->d));
        // ICU 72+ puts a narrow no-break space before the day period
        $this->assertMatchesRegularExpression('/^12:00[ \x{00A0}\x{202F}]PM$/u', $en->time($this->d));
        $this->assertSame('December 2026', $en->date($this->d, ['month' => 'long', 'year' => 'numeric']));
        // timestamps (seconds) and ISO strings are the same instant
        $this->assertSame($en->date($this->d->getTimestamp()), $en->date('2026-12-11T12:00:00Z'));
    }

    public function testIntlNumbersCurrencyAndLists(): void
    {
        $ru = $this->intl('ru');
        $this->assertSame((new \NumberFormatter('ru', \NumberFormatter::DECIMAL))->format(1234567.5), $ru->number(1234567.5));
        $this->assertSame(
            (new \NumberFormatter('ru', \NumberFormatter::CURRENCY))->formatCurrency(10, 'EUR'),
            $ru->currency(10, 'EUR')
        );
        $this->assertSame('портале пациента и email', $ru->list(['портале пациента', 'email']));
        $this->assertSame('a или b', $ru->list(new \ArrayIterator(['a', 'b']), ['type' => 'disjunction']));

        $en = $this->intl('en');
        $this->assertSame('1,234,567.5', $en->number(1234567.5));
        $this->assertSame('€10.00', $en->currency(10, 'EUR'));
        $this->assertSame('26%', $en->number(0.256, ['style' => 'percent']));
        $this->assertSame('1.50', $en->number(1.5, ['minimumFractionDigits' => 2]));
        $this->assertSame('a, b, and c', $en->list(['a', 'b', 'c']));
    }

    public function testIntlRelativeTimeFromADateOrAnAmount(): void
    {
        $ru = $this->intl('ru');
        $now = $this->d;
        $ts = $now->getTimestamp();
        $this->assertSame('в прошлом месяце', $ru->relative($ts - 31 * 86400, ['now' => $now]));
        $this->assertSame('3 дня назад', $ru->relative($ts - 3 * 86400, ['now' => $now]));
        $this->assertSame('через 2 часа', $ru->relative($ts + 2 * 3600, ['now' => $now]));
        $this->assertSame('сейчас', $ru->relative($now, ['now' => $now]));
        $this->assertSame('вчера', $ru->relative(-1, ['unit' => 'day']));
        $this->assertSame('1 день назад', $ru->relative(-1, ['unit' => 'day', 'numeric' => 'always']));

        $en = $this->intl('en');
        $this->assertSame('yesterday', $en->relative(-1, ['unit' => 'days']));
        $this->assertSame('in 5 minutes', $en->relative(5, ['unit' => 'minute']));
        // a narrow style with no data of its own falls back to short / long
        $this->assertNotSame('', $this->intl('de')->relative(-3, ['unit' => 'day', 'style' => 'narrow']));
    }

    public function testIntlListMatchesTheCldrTable(): void
    {
        // The fallback table is meant to be CLDR; check it against ICU where
        // IntlListFormatter exists (PHP 8.5+).
        if (!class_exists(\IntlListFormatter::class)) {
            $this->markTestSkipped('IntlListFormatter needs PHP 8.5+');
        }
        foreach (['en', 'de', 'fr', 'ru', 'pl', 'ja', 'zh', 'es'] as $l) {
            foreach (['conjunction', 'disjunction'] as $type) {
                foreach ([['a', 'b'], ['a', 'b', 'c', 'd']] as $items) {
                    $this->assertSame(
                        (new Formatter($l, true))->list($items, ['type' => $type]),
                        (new Formatter($l, false))->list($items, ['type' => $type]),
                        "$l $type " . count($items)
                    );
                }
            }
        }
    }

    // ---- locale-neutral fallback (no intl) ----

    public function testFallbackRendering(): void
    {
        $f = new Formatter('ru', false);
        $this->assertSame('2026-12-11', $f->date($this->d));
        $this->assertSame('12:00', $f->time($this->d));
        $this->assertSame('2026-12-11 12:00', $f->date($this->d, ['year' => 'numeric', 'hour' => 'numeric']));
        $this->assertSame('1,234,567.5', $f->number(1234567.5));
        $this->assertSame('1234567.5', $f->number(1234567.5, ['useGrouping' => false]));
        $this->assertSame('0.333', $f->number(1 / 3));
        $this->assertSame('-2', $f->number(-2));
        $this->assertSame('EUR 10.00', $f->currency(10, 'EUR'));
        $this->assertSame('JPY 1,000', $f->currency(1000, 'jpy'));
        $this->assertSame('26%', $f->number(0.256, ['style' => 'percent']));
        // lists stay localized via the CLDR table
        $this->assertSame('a, b и c', $f->list(['a', 'b', 'c']));
        $this->assertSame('a или b', $f->list(['a', 'b'], ['type' => 'disjunction']));
        $this->assertSame('a, b, and c', (new Formatter('en', false))->list(['a', 'b', 'c']));
        $this->assertSame('a', $f->list(['a']));
        $this->assertSame('', $f->list([]));
    }

    public function testFallbackRelativeIsEnglish(): void
    {
        $f = new Formatter('ru', false);
        $ts = $this->d->getTimestamp();
        $this->assertSame('last month', $f->relative($ts - 31 * 86400, ['now' => $this->d]));
        $this->assertSame('3 days ago', $f->relative($ts - 3 * 86400, ['now' => $this->d]));
        $this->assertSame('in 2 hours', $f->relative($ts + 2 * 3600, ['now' => $this->d]));
        $this->assertSame('now', $f->relative($this->d, ['now' => $this->d]));
        $this->assertSame('yesterday', $f->relative(-1, ['unit' => 'day']));
        $this->assertSame('1 day ago', $f->relative(-1, ['unit' => 'day', 'numeric' => 'always']));
    }

    // ---- never throws ----

    /** @return array<string, array{bool}> */
    public static function modes(): array
    {
        return ['intl' => [true], 'fallback' => [false]];
    }

    /** @dataProvider modes */
    public function testNeverThrowsOnBadInput(bool $intl): void
    {
        $f = new Formatter('ru', $intl);
        $this->assertSame('Invalid Date', $f->date('not a date'));
        $this->assertSame('Invalid Date', $f->date(''));
        $this->assertSame('Invalid Date', $f->date(null));
        $this->assertSame('Invalid Date', $f->time(['x']));
        $this->assertSame('Invalid Date', $f->relative('not a date'));
        $this->assertSame('Invalid Date', $f->relative(1, ['unit' => 'fortnight']));
        $this->assertSame('NaN', $f->number('abc'));
        $this->assertIsString($f->currency(5, 'not-a-code'));
        $this->assertIsString($f->number(INF));
        $this->assertIsString($f->date($this->d, ['timeZone' => 'Not/AZone', 'month' => 'bogus']));

        $bad = new Formatter('not_a_locale!', $intl);
        $this->assertSame('en', $bad->locale());
        $this->assertSame('1.5', $bad->number(1.5));
    }
}

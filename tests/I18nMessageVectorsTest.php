<?php

declare(strict_types=1);

namespace Shipeasy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipeasy\I18n\Message;

/**
 * Cross-renderer golden vectors for i18n message formatting.
 *
 * tests/fixtures/i18n-message-vectors.json is a byte-identical copy of the
 * canonical packages/core/src/i18n/__fixtures__/message-vectors.json in the
 * shipeasy monorepo (drift-checked there). sdk-ts's i18n.t, the CDN loader's
 * window.i18n.t and every server SDK's t() must turn `message` + `vars` in
 * `locale` into exactly `expected`. Never edit the copy — re-copy it.
 *
 * The expected strings are real CLDR output (U+00A0 grouping in ru, `5.3.2026`
 * in de), so the cases run with ext-intl; without it the Formatter renders
 * locale-neutral by design and only the locale-independent behaviour is checked
 * (testLocaleIndependentRulesWithoutIntl).
 */
final class I18nMessageVectorsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/i18n-message-vectors.json');
        self::assertNotFalse($raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function cases(): iterable
    {
        foreach (self::fixture()['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function testVector(array $case): void
    {
        if (!extension_loaded('intl')) {
            $this->markTestSkipped('ext-intl not loaded — the vectors carry CLDR output');
        }
        $this->assertSame(
            $case['expected'],
            Message::format($case['message'], $case['vars'], $case['locale']),
            $case['name']
        );
    }

    public function testCoversTheWholeContract(): void
    {
        $this->assertSame(1, self::fixture()['version']);
        $this->assertCount(64, self::fixture()['cases']);
    }

    public function testLocaleIndependentRulesWithoutIntl(): void
    {
        $f = fn (string $m, array $v, string $l = 'en') => Message::format($m, $v, $l, false);
        $this->assertSame('She replied', $f('{g, select, female {She} other {They}} replied', ['g' => 'female']));
        $this->assertSame('5 вопросов', $f('{n, plural, one {# вопрос} few {# вопроса} many {# вопросов} other {# вопроса}}', ['n' => 5], 'ru:prod'));
        $this->assertSame('22nd', $f('{n, selectordinal, one {#st} two {#nd} few {#rd} other {#th}}', ['n' => 22]));
        $this->assertSame('Ann and 2 others', $f('{n, plural, offset:1 =1 {just {host}} one {{host} and # other} other {{host} and # others}}', ['n' => 3, 'host' => 'Ann']));
        $this->assertSame('1,200 files', $f('{n, plural, one {# file} other {# files}}', ['n' => 1200]));
        $this->assertSame('Due 2026-03-05', $f('Due {d, date}', ['d' => '2026-03-05T12:00:00Z']));
        $this->assertSame('{d, date}', $f('{d, date}', ['d' => 'not a date']));
        $this->assertSame('{n, number}', $f('{n, number}', ['n' => 'lots']));
        $this->assertSame('Body: {"a": 1} and { } and {', $f('Body: {"a": 1} and { } and {', ['a' => 1]));
    }

    public function testIntegerStyleRoundsHalfAwayFromZeroLikeIntl(): void
    {
        $this->assertSame('3', Message::format('{n, number, integer}', ['n' => 2.5], 'en', false));
        if (extension_loaded('intl')) {
            $this->assertSame('3', Message::format('{n, number, integer}', ['n' => 2.5], 'en'));
        }
    }

    public function testNeverThrows(): void
    {
        foreach (["{", "}", "{{", "{,}", "{n, plural,}", "{n, plural, offset:x {a}}", "\xff{n}", "{n, select, {a}}"] as $m) {
            $this->assertIsString(Message::format($m, ['n' => [1, 2]], 'not a locale!!'));
        }
        $this->assertSame('{n, plural, offset:x other {a}}', Message::format('{n, plural, offset:x other {a}}', ['n' => 1], 'en'));
    }
}

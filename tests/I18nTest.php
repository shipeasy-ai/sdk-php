<?php

declare(strict_types=1);

namespace Shipeasy\Tests;

use PHPUnit\Framework\TestCase;
use Shipeasy\Engine;
use Shipeasy\Env;
use Shipeasy\I18n\Formatter;
use Shipeasy\I18n\Message;
use Shipeasy\I18n\Plurals;

/**
 * Server-side i18n: label fetch + cache, t() with plurals, locale(), and the
 * inline-data / head tags. Plural vectors are ported from sdk-ruby's
 * i18n_plurals_spec.rb so every server SDK picks the same branch.
 * (shipeasy ops #743 / #744 / #740 parity)
 */
final class I18nTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (['SHIPEASY_ENV', 'APP_ENV', 'ENV'] as $k) {
            $this->savedEnv[$k] = getenv($k);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $k => $v) {
            if ($v === false) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv("$k=$v");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
        Engine::resetForTesting();
        \Shipeasy\Logger::setLevel('warn');
    }

    private function setNativeEnv(string $value): void
    {
        foreach (['APP_ENV', 'ENV'] as $k) {
            putenv($k);
            unset($_ENV[$k], $_SERVER[$k]);
        }
        putenv("SHIPEASY_ENV=$value");
        $_ENV['SHIPEASY_ENV'] = $value;
        $_SERVER['SHIPEASY_ENV'] = $value;
    }

    /**
     * A network-enabled engine whose strings fetch is served from $blobs
     * (profile => decoded blob); a profile not in $blobs fails like a network
     * error. Records every fetch.
     *
     * @param array<string, array<string, mixed>> $blobs
     * @param array<string, mixed> $opts configure()-style tag/i18n options
     */
    private function engine(array $blobs, array $opts = []): FakeI18nEngine
    {
        $e = new FakeI18nEngine('srv_key', null, 'prod', true, null, [], null, 'silent', true, true);
        $e->blobs = $blobs;
        (new \ReflectionMethod(Engine::class, 'applyTagOptions'))->invoke(
            $e,
            $opts + ['clientKey' => 'sdk_client_abc', 'profile' => 'en:prod', 'renderKeysOnly' => false]
        );
        return $e;
    }

    private const RU = [
        'q.count.one' => '{{count}} вопрос',
        'q.count.few' => '{{count}} вопроса',
        'q.count.many' => '{{count}} вопросов',
        'q.count.other' => '{{count}} вопроса',
    ];

    // ---- plurals (ported from sdk-ruby) ----

    public function testPicksTheRussianOneFewManyFormByCount(): void
    {
        $e = $this->engine(['ru:prod' => ['locale' => 'ru', 'strings' => self::RU]], ['profile' => 'ru:prod']);
        $this->assertSame('1 вопрос', $e->t('q.count', ['count' => 1]));
        $this->assertSame('3 вопроса', $e->t('q.count', ['count' => 3]));
        $this->assertSame('5 вопросов', $e->t('q.count', ['count' => 5]));
        $this->assertSame('11 вопросов', $e->t('q.count', ['count' => 11]));
        $this->assertSame('21 вопрос', $e->t('q.count', ['count' => 21]));
        $this->assertSame('1.5 вопроса', $e->t('q.count', ['count' => 1.5]));
    }

    public function testFallsBackToOtherThenBareKeyAndIgnoresNonNumericCount(): void
    {
        $e = $this->engine(['en:prod' => ['locale' => 'en', 'strings' => [
            'a.other' => '{{count}} things',
            'b' => '{{count}} b',
        ]]]);
        $this->assertSame('1 things', $e->t('a', ['count' => 1]));
        $this->assertSame('2 b', $e->t('b', ['count' => 2]));
        $this->assertSame('2 b', $e->t('b', ['count' => '2']));
    }

    public function testExpandsIcuPluralBlocksWithTheLocaleRule(): void
    {
        $e = $this->engine(['ru:prod' => ['locale' => 'ru', 'strings' => [
            'q' => 'У вас {count, plural, =0 {нет вопросов} one {# вопрос} few {# вопроса} many {# вопросов} other {# вопроса}}',
        ]]], ['profile' => 'ru:prod']);
        $this->assertSame('У вас нет вопросов', $e->t('q', ['count' => 0]));
        $this->assertSame('У вас 2 вопроса', $e->t('q', ['count' => 2]));
        $this->assertSame('У вас 25 вопросов', $e->t('q', ['count' => 25]));
    }

    public function testLeavesMalformedBlocksAndMissingVariablesVerbatim(): void
    {
        $this->assertSame('{n, plural, one {x}', Message::format('{n, plural, one {x}', ['n' => 1], 'en'));
        $this->assertSame(
            '{n, plural, one {x} other {y}}',
            Message::format('{n, plural, one {x} other {y}}', [], 'en')
        );
        $this->assertSame(
            'a 3 ms',
            Message::format('{n, plural, one {a {m, plural, one {# m} other {# ms}}} other {# n}}', ['n' => 1, 'm' => 3], 'en')
        );
    }

    public function testCoversOtherLocaleFamilies(): void
    {
        $this->assertSame('few', Plurals::category('pl', 22));
        $this->assertSame('many', Plurals::category('pl', 25));
        $this->assertSame('few', Plurals::category('cs', 3));
        $this->assertSame('one', Plurals::category('fr', 0));
        $this->assertSame('two', Plurals::category('ar', 2));
        $this->assertSame('other', Plurals::category('ja', 1));
        $this->assertSame('one', Plurals::category('xx-unknown', 1));
        $this->assertSame('many', Plurals::category('ru:prod', 5));
        $this->assertSame('many', Plurals::category('cs', 1.5));
        $this->assertSame('one', Plurals::category('en', 1.0));
        $this->assertSame('other', Plurals::category('en', 1.5));
        // ordinal (selectordinal) table — CLDR, checked against Intl.PluralRules
        $this->assertSame('one', Plurals::category('en', 21, 'ordinal'));
        $this->assertSame('two', Plurals::category('en', 102, 'ordinal'));
        $this->assertSame('few', Plurals::category('en', 23, 'ordinal'));
        $this->assertSame('other', Plurals::category('en', 13, 'ordinal'));
        $this->assertSame('other', Plurals::category('en', 1.5, 'ordinal'));
        $this->assertSame('one', Plurals::category('en', -1, 'ordinal'));
        $this->assertSame('one', Plurals::category('fr', 1, 'ordinal'));
        $this->assertSame('other', Plurals::category('fr', 2, 'ordinal'));
        $this->assertSame('one', Plurals::category('sv', 22, 'ordinal'));
        $this->assertSame('other', Plurals::category('sv', 12, 'ordinal'));
        $this->assertSame('many', Plurals::category('it', 800, 'ordinal'));
        $this->assertSame('few', Plurals::category('ca', 4, 'ordinal'));
        $this->assertSame('one', Plurals::category('hu', 5, 'ordinal'));
        $this->assertSame('few', Plurals::category('uk', 23, 'ordinal'));
        $this->assertSame('few', Plurals::category('be', 22, 'ordinal'));
        $this->assertSame('one', Plurals::category('ms', 1, 'ordinal'));
        $this->assertSame('other', Plurals::category('ru:prod', 3, 'ordinal'));
        $this->assertSame('one', Plurals::category('xx-unknown', 1, 'ordinal'));
    }

    // ---- t() ----

    public function testMissingBlobOrKeyRendersTheKey(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => ['cart.count' => '{{count}} items']]]);
        $this->assertSame('3 items', $e->t('cart.count', ['count' => 3]));
        $this->assertSame('missing.key', $e->t('missing.key'));
        // fetch failure for this profile ⇒ key, no throw
        $this->assertSame('cart.count', $e->t('cart.count', ['count' => 3], profile: 'de:prod'));
    }

    public function testMissingKeyRendersTheFallbackWithVariablesAndPlurals(): void
    {
        $e = $this->engine(['en:prod' => ['locale' => 'en', 'strings' => ['hi' => 'Hi {{name}}']]]);
        // a present key ignores the fallback
        $this->assertSame('Hi Sam', $e->t('hi', 'Hello {{name}}', ['name' => 'Sam']));
        $this->assertSame('Welcome, Sam', $e->t('email.subject', 'Welcome, {{name}}', ['name' => 'Sam']));
        $this->assertSame(
            '1 question',
            $e->t('q.count', '{count, plural, one {# question} other {# questions}}', ['count' => 1])
        );
        $this->assertSame(
            '5 questions',
            $e->t('q.count', '{count, plural, one {# question} other {# questions}}', ['count' => 5])
        );
        // no fallback ⇒ the key
        $this->assertSame('missing', $e->t('missing'));
    }

    public function testRendersSelectAndOrdinalThroughT(): void
    {
        $e = $this->engine(['en:prod' => ['locale' => 'en', 'strings' => [
            'reply' => '{gender, select, female {She} male {He} other {They}} replied',
            'place' => 'You finished {n, selectordinal, one {#st} two {#nd} few {#rd} other {#th}}',
        ]]]);
        $this->assertSame('She replied', $e->t('reply', ['gender' => 'female']));
        $this->assertSame('They replied', $e->t('reply', ['gender' => 'robot']));
        $this->assertSame('You finished 22nd', $e->t('place', ['n' => 22]));
        // the fallback is a message too
        $this->assertSame('He left', $e->t('gone', '{g, select, male {He} other {They}} left', ['g' => 'male']));
        // a missing variable leaves the block verbatim
        $this->assertSame('{gender, select, female {She} male {He} other {They}} replied', $e->t('reply'));
    }

    public function testRendersDatesThroughTInTheProfileLocale(): void
    {
        if (!extension_loaded('intl')) {
            $this->markTestSkipped('ext-intl not loaded');
        }
        $e = $this->engine(['ru:prod' => ['locale' => 'ru', 'strings' => [
            'due' => 'Срок {d, date}',
        ]]], ['profile' => 'ru:prod']);
        $this->assertSame('Срок 05.03.2026', $e->t('due', ['d' => '2026-03-05T12:00:00Z']));
        $this->assertSame('Срок 05.03.2026', $e->t('due', ['d' => new \DateTimeImmutable('2026-03-05T12:00:00Z')]));
        // an int is epoch MILLISECONDS, as in every Shipeasy SDK
        $this->assertSame('Срок 05.03.2026', $e->t('due', ['d' => 1772712000000]));
        $this->assertSame('Срок {d, date}', $e->t('due', ['d' => 'tomorrow']));
        $this->assertSame(
            'Due March 5, 2026',
            $e->t('due.en', 'Due {d, date, long}', ['d' => '2026-03-05T12:00:00Z'], 'en:prod')
        );
    }

    public function testVariableValuesAreNeverParsedAndNullStaysVerbatim(): void
    {
        $e = $this->engine(['en:prod' => ['locale' => 'en', 'strings' => ['hi' => 'Hi {{name}} {n, plural, one {# x} other {# xs}}']]]);
        $this->assertSame('Hi {n} 2 xs', $e->t('hi', ['name' => '{n}', 'n' => 2]));
        $this->assertSame('Hi {{name}} 1 x', $e->t('hi', ['name' => null, 'n' => 1]));
    }

    public function testUnfetchableProfileRendersTheFallbackInTheProfileLocale(): void
    {
        $e = $this->engine([]);
        $this->assertSame(
            '3 вопроса',
            $e->t('q', '{count, plural, one {# вопрос} few {# вопроса} many {# вопросов} other {# вопроса}}', ['count' => 3], 'ru:prod')
        );
        $this->assertSame('q', $e->t('q', null, ['count' => 3], 'ru:prod'));
    }

    public function testAnArrayInTheFallbackPositionIsTheVariables(): void
    {
        $e = $this->engine(['ru:prod' => ['locale' => 'ru', 'strings' => self::RU]], ['profile' => 'ru:prod']);
        $this->assertSame('5 вопросов', $e->t('q.count', ['count' => 5]));
        // explicit $variables win on a clash
        $this->assertSame('2 вопроса', $e->t('q.count', ['count' => 5], ['count' => 2]));
    }

    public function testFallbackNeverReplacesTheKeyInKeysOnlyOrOfflineModes(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => []]], ['renderKeysOnly' => true]);
        $this->assertSame('a.b', $e->t('a.b', 'Fallback {{x}}', ['x' => 1]));

        Engine::configureForTesting(['renderKeysOnly' => false]);
        $this->assertSame('a.b', \Shipeasy\t('a.b', 'Fallback'));

        $offline = new Engine('srv_key', null, 'prod', true, null, [], null, 'silent', true, false);
        $this->assertSame('a.b', $offline->t('a.b', 'Fallback'));
    }

    public function testInterpolatesEveryVariable(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => ['hi' => 'Hi {{name}}, {{n}} new ({{flag}})']]]);
        $this->assertSame('Hi Sam, 2.5 new (true)', $e->t('hi', ['name' => 'Sam', 'n' => 2.5, 'flag' => true]));
    }

    public function testRenderKeysOnlyReturnsTheKeyWithoutFetching(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => ['checkout.cta' => 'Buy']]], ['renderKeysOnly' => true]);
        $this->assertSame('checkout.cta', $e->t('checkout.cta', ['name' => 'Sam']));
        $this->assertSame([], $e->calls);
    }

    public function testRenderKeysOnlyDefaultsToTheTestEnv(): void
    {
        $this->setNativeEnv('test');
        $this->assertTrue(Env::isTestEnv());
        $e = $this->engine(['en:prod' => ['strings' => ['k' => 'v']]], ['renderKeysOnly' => null]);
        $this->assertSame('k', $e->t('k'));

        $this->setNativeEnv('testing'); // Laravel's phpunit.xml
        $this->assertTrue(Env::isTestEnv());

        $this->setNativeEnv('production');
        $this->assertFalse(Env::isTestEnv());
        $this->assertSame('v', $e->t('k'));
    }

    public function testTestModeEngineNeverFetchesAndRendersKeys(): void
    {
        Engine::configureForTesting(['profile' => 'ru:prod', 'renderKeysOnly' => false]);
        $this->assertSame('a.b', \Shipeasy\t('a.b', ['count' => 2]));
        $this->assertNull(\Shipeasy\i18nLabels());
        $this->assertSame('', \Shipeasy\i18nInlineData());
        $this->assertSame('ru', \Shipeasy\i18nLocale());
    }

    // ---- label fetch + cache ----

    public function testCachesPerKeyAndProfileWithinTheTtl(): void
    {
        $e = $this->engine([
            'en:prod' => ['locale' => 'en', 'strings' => ['k' => 'v']],
            'ru:prod' => ['locale' => 'ru', 'strings' => ['k' => 'в']],
        ]);
        $e->t('k');
        $e->t('k');
        $e->i18nLocale();
        $e->t('k', profile: 'ru:prod');
        $this->assertSame(['en:prod', 'ru:prod'], $e->calls);
        $this->assertSame('sdk_client_abc', $e->keys[0]);
    }

    public function testZeroTtlRefetches(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => ['k' => 'v']]], ['i18nCacheTtl' => 0]);
        $e->t('k');
        $e->t('k');
        $this->assertCount(2, $e->calls);
    }

    public function testFailureIsRememberedBrieflyAndKeepsAStaleCopy(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => ['k' => 'v']]], ['i18nCacheTtl' => 0]);
        $this->assertSame('v', $e->t('k'));
        $e->blobs = []; // CDN goes away
        $this->assertSame('v', $e->t('k'), 'stale copy served on failure');

        $f = $this->engine([]);
        $this->assertNull($f->i18nLabels());
        $this->assertNull($f->i18nLabels());
        $this->assertCount(1, $f->calls, 'a failure is not refetched on every call');
    }

    public function testFallsBackToTheServerKeyWhenNoClientKey(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => []]], ['clientKey' => '']);
        $e->i18nLabels();
        $this->assertSame(['srv_key'], $e->keys);
    }

    // ---- locale ----

    public function testLocaleResolution(): void
    {
        $e = $this->engine([
            'pt:prod' => ['locale' => 'pt-BR', 'strings' => []],
            'ru:prod' => ['strings' => []],
        ]);
        $this->assertSame('pt-BR', $e->i18nLocale('pt:prod'));      // blob locale wins
        $this->assertSame('ru', $e->i18nLocale('ru:prod'));         // profile language
        $this->assertSame('zh-Hant', $e->i18nLocale('zh-Hant:prod')); // fetch fails, profile still names it
        $this->assertSame('en', $e->i18nLocale('marketing'));       // not a locale tag
        $this->assertSame('en', $e->i18nLocale());                  // configured en:prod (fetch failed)
    }

    public function testFormatIsBoundToTheProfileLocale(): void
    {
        $e = $this->engine(['ru:prod' => ['locale' => 'ru', 'strings' => []]]);
        $f = $e->i18nFormat('ru:prod');
        $this->assertInstanceOf(Formatter::class, $f);
        $this->assertSame('ru', $f->locale());
        $this->assertSame('a, b и c', $f->list(['a', 'b', 'c']));
        $this->assertSame('en', $e->i18nFormat()->locale());
    }

    // ---- tags ----

    public function testInlineDataIsEscapedSoAValueCannotBreakOut(): void
    {
        $e = $this->engine(['en:prod' => ['locale' => 'en', 'strings' => [
            'evil' => "</script><script>alert(1)</script><!-- & \u{2028}\u{2029}",
            'ok' => 'Привет',
        ]]]);
        $tag = $e->i18nInlineData();
        $this->assertStringStartsWith('<script id="i18n-data" type="application/json">', $tag);
        $this->assertStringEndsWith('</script>', $tag);
        $body = substr($tag, strlen('<script id="i18n-data" type="application/json">'), -strlen('</script>'));
        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsString('>', $body);
        $this->assertStringNotContainsString('&', $body);
        $this->assertStringNotContainsString("\u{2028}", $body);
        $this->assertStringNotContainsString("\u{2029}", $body);
        $this->assertSame(
            ['locale' => 'en', 'strings' => [
                'evil' => "</script><script>alert(1)</script><!-- & \u{2028}\u{2029}",
                'ok' => 'Привет',
            ]],
            json_decode($body, true)
        );
    }

    public function testInlineDataKeepsStringsAnObjectAndIsEmptyWithoutABlob(): void
    {
        $e = $this->engine(['en:prod' => ['strings' => []]]);
        $this->assertStringContainsString('{"strings":{}}', $e->i18nInlineData());
        $this->assertSame('', $e->i18nInlineData('xx:prod'));
    }

    public function testScriptTagHonoursPerCallProfileAndHideUntilReady(): void
    {
        $e = $this->engine([]);
        $tag = $e->i18nScriptTag();
        $this->assertStringEndsWith('></script>', $tag);
        $this->assertStringNotContainsString('/>', $tag);
        $this->assertStringContainsString('data-key="sdk_client_abc"', $tag);
        $this->assertStringContainsString('data-profile="en:prod"', $tag);
        $this->assertStringNotContainsString('data-hide-until-ready', $tag);
        $this->assertStringContainsString('data-profile="ru:prod"', $e->i18nScriptTag(null, 'ru:prod'));
        $this->assertStringContainsString(
            'data-hide-until-ready="true"',
            $e->i18nScriptTag(null, null, ['hideUntilReady' => true])
        );
    }

    /** sdk-ruby #740: inline data and loader must name the SAME profile. */
    public function testHeadTagsCarryTheSameProfileOnBothHalves(): void
    {
        $e = $this->engine([
            'ru:prod' => ['locale' => 'ru', 'strings' => ['greeting' => 'Привет']],
            'en:prod' => ['locale' => 'en', 'strings' => ['greeting' => 'Hello']],
        ]);
        $head = $e->i18nHeadTags('ru:prod');
        $this->assertSame(['ru:prod'], $e->calls);
        $this->assertStringContainsString('Привет', $head);
        $this->assertStringContainsString('data-profile="ru:prod"', $head);
        $this->assertStringNotContainsString('data-profile="en:prod"', $head);

        $head .= "\n<script src=\"/bootstrap.js\"></script>";
        $this->assertSame(substr_count($head, '<script'), substr_count($head, '</script>'));
        $this->assertStringNotContainsString('/>', $head);

        $this->assertStringContainsString('data-profile="en:prod"', $e->i18nHeadTags());
    }

    public function testHeadTagsWithoutABlobIsJustTheLoader(): void
    {
        $e = $this->engine([]);
        $this->assertSame($e->i18nScriptTag(null, 'ru:prod'), $e->i18nHeadTags('ru:prod'));
    }

    public function testPackageLevelFunctionsDelegateToTheConfiguredEngine(): void
    {
        $e = $this->engine(['ru:prod' => ['locale' => 'ru', 'strings' => self::RU]], ['profile' => 'ru:prod']);
        Engine::setDefault($e);
        $this->assertSame('5 вопросов', \Shipeasy\t('q.count', ['count' => 5]));
        $this->assertSame('Fallback 2', \Shipeasy\t('nope', 'Fallback {{n}}', ['n' => 2], 'ru:prod'));
        $this->assertSame('ru', \Shipeasy\i18nLocale());
        $this->assertSame('ru', \Shipeasy\i18nFormat()->locale());
        $this->assertSame(self::RU, \Shipeasy\i18nLabels()['strings']);
        $this->assertStringContainsString('i18n-data', \Shipeasy\i18nInlineData());
        $this->assertStringContainsString('loader.js', \Shipeasy\i18nHeadTags());
    }
}

/** Engine whose strings fetch is served from memory. */
class FakeI18nEngine extends Engine
{
    /** @var array<string, array<string, mixed>> */
    public array $blobs = [];
    /** @var array<int, string> */
    public array $calls = [];
    /** @var array<int, string> */
    public array $keys = [];

    protected function fetchI18nStrings(string $profile, string $sdkKey): ?array
    {
        $this->calls[] = $profile;
        $this->keys[] = $sdkKey;
        if (!isset($this->blobs[$profile])) {
            throw new \RuntimeException('network down');
        }
        $data = $this->blobs[$profile];
        $blob = ['strings' => $data['strings'] ?? []];
        if (isset($data['locale'])) {
            $blob = ['locale' => $data['locale']] + $blob;
        }
        return $blob;
    }
}

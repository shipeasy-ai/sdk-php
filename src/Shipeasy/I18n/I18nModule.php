<?php

declare(strict_types=1);

namespace Shipeasy\I18n;

use Shipeasy\Engine;
use Shipeasy\Env;
use Shipeasy\Logger;
use Shipeasy\Module;
use Shipeasy\Modules;

/**
 * The i18n module: server-side `t()`, locale formatters, the profile's strings
 * (labels / inline data) and the loader `<script>` tag. Fetches the profile's
 * strings from the CDN on the first render that needs them, never at
 * configure.
 *
 * ```php
 * Shipeasy\configure($key, null, [
 *     'clientKey' => $_ENV['SHIPEASY_CLIENT_KEY'],
 *     'modules' => [Shipeasy\I18n\I18nModule::class],
 * ]);
 * echo Shipeasy\t('checkout.cta', 'Buy now');
 * ```
 *
 * Options read from configure(): `profile`, `clientKey`, `cdnBaseUrl`,
 * `i18nCacheTtl` (seconds, default 60) and `renderKeysOnly` (default: on in a
 * test env).
 */
final class I18nModule implements Module
{
    /**
     * In-process strings cache, keyed `sdkKey|profile`.
     *
     * @var array<string, array{blob: array<string, mixed>|null, expires: float}>
     */
    private array $cache = [];

    public static function moduleName(): string
    {
        return Modules::I18N;
    }

    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * The i18n loader `<script>` tag (PUBLIC client key). Every argument falls
     * back to configure(): $clientKey → `clientKey`, $profile → `profile`,
     * $opts['baseUrl'] → `cdnBaseUrl`. $opts['hideUntilReady'] adds
     * `data-hide-until-ready="true"`.
     *
     * @param array<string, mixed> $opts
     */
    public function scriptTag(?string $clientKey = null, ?string $profile = null, array $opts = []): string
    {
        $base = Engine::cdnBase($opts['baseUrl'] ?? $this->engine->option('cdnBaseUrl'));
        $key = $clientKey ?? $this->engine->option('clientKey') ?? '';
        $this->engine->warnMissingTagSetting('i18nScriptTag', 'clientKey', (string) $key);
        $src = htmlspecialchars($base . '/sdk/i18n/loader.js', ENT_QUOTES);
        // Explicit close tag: HTML has no self-closing <script/>.
        return '<script src="' . $src . '" '
            . Engine::attr('data-key', (string) $key) . ' '
            . Engine::attr('data-profile', $this->profile($profile))
            . (!empty($opts['hideUntilReady']) ? ' data-hide-until-ready="true"' : '')
            . '></script>';
    }

    /**
     * The profile's published strings blob, or null when it cannot be had.
     * Cached in-process per (key, profile) for `i18nCacheTtl` seconds. Never
     * throws.
     *
     * @return array{locale?: string, strings: array<string, string>}|null
     */
    public function labels(?string $profile = null): ?array
    {
        $profile = $this->profile($profile);
        // Test / offline / network-gated engines never fetch: t() renders keys.
        if ($this->engine->isLocalOnly()) {
            return null;
        }
        $clientKey = (string) ($this->engine->option('clientKey') ?? '');
        $key = $clientKey !== '' ? $clientKey : $this->engine->apiKey();
        if ($key === '') {
            $this->engine->warnMissingTagSetting('i18nLabels', 'clientKey', $key);
            return null;
        }
        $cacheKey = $key . '|' . $profile;
        $now = microtime(true);
        $hit = $this->cache[$cacheKey] ?? null;
        if ($hit !== null && $hit['expires'] > $now) {
            return $hit['blob'];
        }

        $ttl = $this->cacheTtl();
        $blob = null;
        try {
            $raw = $this->engine->fetchI18nStringsFor($profile, $key);
            $blob = $raw === null ? null : self::normalize($raw);
        } catch (\Throwable $e) {
            Logger::warn("i18nLabels('$profile'): failed to fetch strings — " . $e->getMessage());
        }
        if ($blob === null) {
            // Keep serving a stale copy rather than regressing a page to raw
            // keys on a CDN blip; remember the failure briefly either way.
            $stale = $hit['blob'] ?? null;
            $this->store($cacheKey, $stale, $now + min($ttl, 10));
            return $stale;
        }
        $this->store($cacheKey, $blob, $now + $ttl);
        return $blob;
    }

    /**
     * Server-side translate. See {@see \Shipeasy\t()}. Never throws.
     *
     * @param string|array<string, mixed>|null $fallback
     * @param array<string, mixed> $variables
     */
    public function t(string $key, string|array|null $fallback = null, array $variables = [], ?string $profile = null): string
    {
        try {
            if (is_array($fallback)) {
                $variables = $variables + $fallback;
                $fallback = null;
            }
            if ($this->rendersKeysOnly() || $this->engine->isLocalOnly()) {
                return $key;
            }
            $profile = $this->profile($profile);
            $blob = $this->labels($profile);
            $strings = $blob['strings'] ?? [];
            $locale = $blob['locale'] ?? explode(':', $profile)[0];
            $value = null;
            foreach (Plurals::candidateKeys($key, $variables, $locale) as $candidate) {
                if (isset($strings[$candidate])) {
                    $value = $strings[$candidate];
                    break;
                }
            }
            $value ??= $fallback ?? $key;
            return Message::format((string) $value, $variables, $locale);
        } catch (\Throwable $e) {
            Logger::warn("t('$key'): rendered the key — " . $e->getMessage());
            return $key;
        }
    }

    /**
     * BCP 47 locale for a profile: the blob's `locale`, else the profile's
     * language when it is shaped like a locale tag, else `en`.
     */
    public function locale(?string $profile = null): string
    {
        $profile = $this->profile($profile);
        $blob = $this->labels($profile);
        $fromBlob = $blob['locale'] ?? null;
        if (is_string($fromBlob) && $fromBlob !== '') {
            return $fromBlob;
        }
        $head = explode(':', $profile)[0];
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $head) === 1 ? $head : 'en';
    }

    public function format(?string $profile = null): Formatter
    {
        return new Formatter($this->locale($profile));
    }

    /**
     * The profile's strings as `<script id="i18n-data" type="application/json">`,
     * escaped so no value can close the element. '' when unavailable.
     */
    public function inlineData(?string $profile = null): string
    {
        $blob = $this->labels($this->profile($profile));
        if ($blob === null) {
            return '';
        }
        // strings must stay a JSON object even when empty ([] would be an array).
        $blob['strings'] = (object) $blob['strings'];
        $json = json_encode(
            $blob,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
                | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (!is_string($json)) {
            return '';
        }
        return '<script id="i18n-data" type="application/json">' . $json . '</script>';
    }

    /**
     * inlineData() + scriptTag() for ONE profile — the loader re-fetches
     * whatever its data-profile names, so both halves must carry the same one.
     *
     * @param array<string, mixed> $opts
     */
    public function headTags(?string $profile = null, array $opts = []): string
    {
        $profile = $this->profile($profile);
        $inline = $this->inlineData($profile);
        $loader = $this->scriptTag($opts['clientKey'] ?? null, $profile, $opts);
        return $inline === '' ? $loader : $inline . "\n" . $loader;
    }

    /**
     * Keep only what t() and the inline tag rely on: a string `locale` and a
     * flat string map.
     *
     * @param array<mixed> $data
     * @return array{locale?: string, strings: array<string, string>}
     */
    public static function normalize(array $data): array
    {
        $strings = [];
        foreach ((is_array($data['strings'] ?? null) ? $data['strings'] : []) as $k => $v) {
            if (is_scalar($v)) {
                $strings[(string) $k] = (string) $v;
            }
        }
        $blob = ['strings' => $strings];
        if (is_string($data['locale'] ?? null) && $data['locale'] !== '') {
            $blob = ['locale' => $data['locale']] + $blob;
        }
        return $blob;
    }

    /** @param array<string, mixed>|null $blob */
    private function store(string $cacheKey, ?array $blob, float $expires): void
    {
        // Bounded: a caller deriving profiles from input mustn't grow this forever.
        if (count($this->cache) >= 200 && !isset($this->cache[$cacheKey])) {
            $this->cache = [];
        }
        $this->cache[$cacheKey] = ['blob' => $blob, 'expires' => $expires];
    }

    private function profile(?string $profile): string
    {
        return ($profile ?? '') !== '' ? (string) $profile : (string) ($this->engine->option('profile') ?? 'en:prod');
    }

    private function cacheTtl(): int
    {
        $ttl = $this->engine->option('i18nCacheTtl');
        return is_numeric($ttl) ? max(0, (int) $ttl) : 60;
    }

    private function rendersKeysOnly(): bool
    {
        $opt = $this->engine->option('renderKeysOnly');
        return $opt === null ? Env::isTestEnv() : (bool) $opt;
    }
}

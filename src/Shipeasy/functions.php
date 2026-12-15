<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * Package-level facade. The ergonomic front door is configure() + the
 * user-bound Client; the see() functions are backed by the default engine (the
 * configured/last-constructed Engine, the server-SDK analog of TS's
 * shipeasy({key}) configure call). Use $engine->see(...) to target a specific
 * engine.
 *
 * These functions are autoloaded via composer "autoload.files".
 */

/** The SDK version string (mirror of Engine::VERSION as a namespaced const). */
const VERSION = Engine::VERSION;

/**
 * Configure the process-wide Shipeasy engine (first-config-wins) and store the
 * optional attributes transform used by every user-bound {@see Client}. Fires
 * the one-shot fetch so `new Client($user)->getFlag(...)` resolves against real
 * rules without an explicit init call.
 *
 * ```php
 * use function Shipeasy\configure;
 * use Shipeasy\Client;
 *
 * configure($_ENV['SHIPEASY_SERVER_KEY'], fn ($u) => [
 *     'user_id' => $u->id,
 *     'plan'    => $u->plan,
 * ]);
 *
 * $on = (new Client($currentUser))->getFlag('new_checkout');
 * ```
 *
 * @param string $apiKey The Shipeasy **server** key.
 * @param callable|null $attributes (yourUser) -> attributeMap; default identity.
 * @param array<string, mixed> $opts Extra Engine options (baseUrl, env,
 *        isNetworkEnabled, disableTelemetry, telemetryUrl, privateAttributes,
 *        stickyStore, logLevel, disableInternalErrorReporting, devOverrides). `logLevel` is one
 *        of 'silent'|'error'|'warn'|'info'|'debug' (default 'warn') and sets the
 *        SDK's own diagnostic verbosity. `disableInternalErrorReporting` opts
 *        out of the internal self-monitoring channel (SDK-internal errors shipped
 *        to Shipeasy's own project, not yours) — default ON. `isNetworkEnabled`
 *        and `disableTelemetry` default to environment-derived values (egress ON
 *        in production, OFF everywhere else — see {@see Env}); pass explicit
 *        booleans to override. `clientKey` (the PUBLIC client key), `profile`,
 *        `projectId` and `cdnBaseUrl` are the defaults the SSR tag helpers
 *        ({@see i18nScriptTag()}, {@see bootstrapScriptTag()},
 *        {@see devtoolsScriptTag()}) use when the callsite passes no argument.
 *        `devOverrides` (default false) opts in to the unsigned dev-only
 *        `se_ov_dev` URL-override cookie — honoured only in a non-production
 *        process (SHIPEASY_ENV, then APP_ENV); ignored with one warning in prod.
 *        `i18nCacheTtl` (seconds, default 60) bounds how long a fetched i18n
 *        strings blob is reused by {@see t()} and friends; `renderKeysOnly`
 *        (default: on when SHIPEASY_ENV/APP_ENV/ENV is "test" or "testing")
 *        makes {@see t()} return the key verbatim.
 *        `modules` is the list of modules to start — module classes such as
 *        `Shipeasy\Flags\FlagsModule::class` (or names: 'flags'). Leave it out
 *        and every module starts. Only listed modules fetch and answer; a call
 *        into an unlisted one warns once and returns its default
 *        ({@see Modules}).
 */
function configure(string $apiKey, ?callable $attributes = null, array $opts = []): Engine
{
    return Engine::configure($apiKey, $attributes, $opts);
}

/**
 * Configure Shipeasy in **test mode** — a drop-in sibling of {@see configure()}
 * with no network, ever (no api key needed). Seed `flags` (`name => bool`),
 * `configs` (`name => value`), `experiments` (`name => [group, params]`), and an
 * optional `attributes` transform, then read through `new Client($user)`.
 * REPLACES any prior config so tests can reconfigure between cases.
 *
 * @param array<string, mixed> $opts
 */
function configureForTesting(array $opts = []): Engine
{
    return Engine::configureForTesting($opts);
}

/**
 * Configure Shipeasy **offline** — evaluate the REAL rules from an in-memory
 * `snapshot` (`['flags' => ..., 'experiments' => ...]`) or a JSON `path`, with no
 * network. Optional `flags`/`configs`/`experiments` overrides layer on top.
 * REPLACES any prior config.
 *
 * @param array<string, mixed> $opts
 */
function configureForOffline(array $opts = []): Engine
{
    return Engine::configureForOffline($opts);
}

/** @internal Resolve the configured global engine or throw a clear error. */
function _requireGlobal(string $fn): Engine
{
    $engine = Engine::getDefault();
    if ($engine === null) {
        throw new \RuntimeException(
            "[shipeasy] $fn() called before Shipeasy\\configure() (or a configureFor* sibling)"
        );
    }
    return $engine;
}

/**
 * Force `getFlag($name)` -> $value on the spot, for the current configuration —
 * a quick in-test override layered on top of whatever configureForTesting /
 * configureForOffline (or configure) set up. Wins over the blob until
 * {@see clearOverrides()}. Throws when the flags module is not configured (an
 * ignored override would hide a broken test).
 */
function overrideFlag(string $name, bool $value): void
{
    _requireGlobal('overrideFlag')->overrideFlag($name, $value);
}

/** Force `getConfig($name)` -> $value on the spot (see {@see overrideFlag()}). */
function overrideConfig(string $name, mixed $value): void
{
    _requireGlobal('overrideConfig')->overrideConfig($name, $value);
}

/**
 * Force the experiment $name to assign $group with $params on the spot — it
 * surfaces through `universe($name)->assign()` (see {@see overrideFlag()}).
 */
function overrideExperiment(string $name, string $group, mixed $params): void
{
    _requireGlobal('overrideExperiment')->overrideExperiment($name, $group, $params);
}

/**
 * Drop every on-the-spot flag/config/experiment override — INCLUDING the seed
 * from configureForTesting (test mode has no blob beneath, so everything reverts
 * to empty-blob defaults). Under configureForOffline the snapshot remains.
 */
function clearOverrides(): void
{
    _requireGlobal('clearOverrides')->clearOverrides();
}

/**
 * Scope the signed DevTools override cookie (`se_ov`) around $fn so every
 * `Client` read inside it honours the overrides a signed-in DevTools user set
 * (including `?se_gate_x=true` mirrored into the cookie). Pass the request's raw
 * `Cookie` header (or the bare `se_ov` value); it is verified once, against the
 * project key Shipeasy serves with the flags (fail closed — missing key, bad
 * signature or expiry means no overrides). Precedence: programmatic
 * `overrideFlag()` etc. > signed cookie > normal evaluation. Always clears the
 * scope afterwards. Under PHP-FPM you do not need this: `$_COOKIE['se_ov']` is
 * picked up automatically. Use it from Laravel/Symfony/PSR-15 middleware or a
 * Swoole/RoadRunner request handler.
 *
 * ```php
 * return Shipeasy\withRequestOverrides($request->headers->get('Cookie'), fn () => $next($request));
 * ```
 *
 * Pass the request's `X-Shipeasy-Overrides` header as $overridesHeader for APIs on
 * a sibling subdomain / token-auth APIs: it carries the same cookies in
 * Cookie-header syntax and fills in per cookie name when the `Cookie` header lacks
 * it. Under PHP-FPM `$_SERVER['HTTP_X_SHIPEASY_OVERRIDES']` is read automatically.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function withRequestOverrides(?string $cookieHeader, callable $fn, ?string $overridesHeader = null): mixed
{
    return RequestOverrides::run($cookieHeader, $fn, $overridesHeader);
}

/**
 * Register a change listener on the configured global engine. Returns an
 * unsubscribe callable. (PHP is request-scoped and has no background poll, so
 * this fires only if a long-running runtime calls the engine's refresh on a
 * schedule.)
 */
function onChange(callable $fn): callable
{
    return _requireGlobal('onChange')->onChange($fn);
}

/**
 * Return the cross-platform SSR bootstrap `<script>` tag for a request (no key
 * embedded), via the configured global engine — call {@see configure()} first.
 *
 * Every argument is optional: no $user renders an anonymous request, and
 * $opts['i18nProfile'] / $opts['baseUrl'] fall back to the `profile` /
 * `cdnBaseUrl` passed to configure().
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $opts
 */
function bootstrapScriptTag(array $user = [], array $opts = []): string
{
    return _requireGlobal('bootstrapScriptTag')->bootstrapScriptTag($user, $opts);
}

/**
 * Return the i18n loader `<script>` tag (public client key) for SSR, via the
 * configured global engine — call {@see configure()} first.
 *
 * Every argument is optional — $clientKey, $profile and $opts['baseUrl'] fall
 * back to the `clientKey` / `profile` / `cdnBaseUrl` passed to configure(), so
 * the normal call is `i18nScriptTag()`. $opts['hideUntilReady'] adds
 * `data-hide-until-ready="true"`. To also inline the strings, use
 * {@see i18nHeadTags()}.
 *
 * @param array<string, mixed> $opts
 */
function i18nScriptTag(?string $clientKey = null, ?string $profile = null, array $opts = []): string
{
    return _requireGlobal('i18nScriptTag')->i18nScriptTag($clientKey, $profile, $opts);
}

/**
 * Server-side translate, via the configured global engine — call
 * {@see configure()} first. Same contract as sdk-ts's `i18n.t(key, fallback,
 * vars)`. Never throws.
 *
 * ```php
 * echo Shipeasy\t('checkout.cta');
 * echo Shipeasy\t('checkout.cta', 'Buy now');                    // fallback copy
 * echo Shipeasy\t('email.subject', 'Welcome, {{name}}', ['name' => $name]);
 * echo Shipeasy\t('cart.items', ['count' => 3]);                 // array here = variables
 * echo Shipeasy\t('greeting', ['name' => $name], profile: 'ru:prod'); // per-call profile
 * ```
 *
 * - A missing key, or a profile whose strings can't be fetched, renders
 *   $fallback with the same variables and plural rules; with no fallback, the key.
 * - `{{var}}` placeholders are replaced from $variables.
 * - A numeric `count` picks the plural key `key.<category>` (CLDR cardinal rules
 *   for the profile's locale: zero/one/two/few/many/other), then `key.other`,
 *   then `key`.
 * - ICU blocks in a value — `{count, plural, =0 {none} one {# item} other {# items}}`
 *   — are expanded (`=N` beats the category; `#` is the number).
 * - With `renderKeysOnly` (default on in a test env), and on an offline / test-mode
 *   engine, the key comes back verbatim.
 * - Translations are fetched once per (key, profile) and cached in-process for
 *   `i18nCacheTtl` seconds.
 *
 * @param string|array<string, mixed>|null $fallback Copy for a missing key; an
 *        array here is taken as $variables.
 * @param array<string, mixed> $variables
 * @param string|null $profile Defaults to the `profile` passed to configure().
 */
function t(string $key, string|array|null $fallback = null, array $variables = [], ?string $profile = null): string
{
    return _requireGlobal('t')->t($key, $fallback, $variables, $profile);
}

/**
 * The profile's published strings — `['locale' => 'ru', 'strings' => [...]]` —
 * or null when unavailable (offline, no key, fetch failure). Never throws.
 *
 * @return array{locale?: string, strings: array<string, string>}|null
 */
function i18nLabels(?string $profile = null): ?array
{
    return _requireGlobal('i18nLabels')->i18nLabels($profile);
}

/**
 * BCP 47 locale for a profile (default: the configured one): the strings blob's
 * `locale`, else the profile's language (`ru` for `ru:prod`), else `en`.
 */
function i18nLocale(?string $profile = null): string
{
    return _requireGlobal('i18nLocale')->i18nLocale($profile);
}

/**
 * Formatters bound to {@see i18nLocale()} — `date`, `time`, `number`,
 * `currency`, `list`, `relative`. Uses ext-intl when loaded, a locale-neutral
 * rendering otherwise; never throws.
 *
 * ```php
 * $f = Shipeasy\i18nFormat();               // or i18nFormat('ru:prod')
 * $f->date($order->created_at);             // 11.12.2026
 * $f->currency(10, 'EUR');                  // 10,00 €
 * $f->list(['email', 'SMS']);               // email и SMS
 * $f->relative($comment->created_at);       // 3 дня назад
 * ```
 */
function i18nFormat(?string $profile = null): I18n\Formatter
{
    return _requireGlobal('i18nFormat')->i18nFormat($profile);
}

/**
 * The profile's strings inlined as `<script id="i18n-data" type="application/json">`
 * (escaped so no value can close the element), or '' when unavailable.
 */
function i18nInlineData(?string $profile = null): string
{
    return _requireGlobal('i18nInlineData')->i18nInlineData($profile);
}

/**
 * {@see i18nInlineData()} + {@see i18nScriptTag()} for the same profile — the
 * one call for a document `<head>`. Pass the request's profile (e.g. the
 * signed-in user's language) and both halves carry it.
 *
 * $opts: ['clientKey' => string, 'baseUrl' => string, 'hideUntilReady' => bool].
 *
 * @param array<string, mixed> $opts
 */
function i18nHeadTags(?string $profile = null, array $opts = []): string
{
    return _requireGlobal('i18nHeadTags')->i18nHeadTags($profile, $opts);
}

/**
 * Return the devtools overlay `<script>` tag (hosted se-devtools.js; opens with
 * Shift+Alt+S or `?se=1`), via the configured global engine — call
 * {@see configure()} first.
 *
 * Every argument is optional — $projectId, $opts['clientKey'] and
 * $opts['baseUrl'] fall back to the `projectId` / `clientKey` / `cdnBaseUrl`
 * passed to configure(). $opts['defer'] defaults to true.
 *
 * @param array<string, mixed> $opts
 */
function devtoolsScriptTag(?string $projectId = null, array $opts = []): string
{
    return _requireGlobal('devtoolsScriptTag')->devtoolsScriptTag($projectId, $opts);
}

/**
 * Register the engine backing the package-level see() functions and the
 * user-bound Client. Called automatically when an Engine is constructed (last
 * wins); configure() uses first-config-wins.
 */
function set_default_client(Engine $engine): void
{
    Engine::setDefault($engine);
}

/**
 * Report a caught throwable (or thrown non-throwable) via the default engine.
 * Before any engine exists — or when the errors module is not configured — this
 * logs a warning and returns an inert chain ({@see NullSeeChain}). It NEVER
 * throws.
 */
function see(mixed $problem): SeeChainInterface
{
    $engine = Engine::getDefault();
    if ($engine === null) {
        Logger::warn('see() called before an engine was created — error dropped');
        return new NullSeeChain();
    }
    return $engine->see($problem);
}

/** Report a non-exception problem via the default engine. */
function seeViolation(string $name): SeeChainInterface
{
    $engine = Engine::getDefault();
    if ($engine === null) {
        Logger::warn('seeViolation() called before an engine was created — error dropped');
        return new NullSeeChain();
    }
    return $engine->seeViolation($name);
}

/**
 * Mark an exception as expected control flow (reports nothing). Works without an
 * engine — it only stamps the throwable.
 */
function controlFlowException(\Throwable $err): ControlFlowChain
{
    $engine = Engine::getDefault();
    return $engine === null ? new ControlFlowChain($err) : $engine->controlFlowException($err);
}

/**
 * Attach ambient context that merges into EVERY see() report firing later in
 * this request, from anywhere — no need to thread it into the catch block:
 *
 * ```php
 * Shipeasy\addExtras(['order_id' => $order->id, 'tenant' => $tenant->slug]);
 * // ...later, somewhere else in the same request...
 * try {
 *     charge($order);
 * } catch (\Throwable $e) {
 *     Shipeasy\see($e)->causesThe('checkout')->to('use cached prices');
 *     // ^ report carries order_id + tenant automatically
 * }
 * ```
 *
 * A chained ->extras() / ->to() extra of the same key wins over an ambient one.
 * Works with no engine configured (it only writes the buffer) and never throws.
 *
 * PHP is share-nothing per request: under PHP-FPM / mod_php the buffer resets
 * per request automatically. Under a long-running runtime (Swoole / RoadRunner /
 * a resident worker loop) the app MUST call {@see clearExtras()} at request end
 * so context never leaks into the next request.
 *
 * @param array<string, mixed> $extras
 */
function addExtras(array $extras): void
{
    SeeContext::add($extras);
}

/**
 * Drop the ambient see() extras buffer for the current request. Required at
 * request end under long-running runtimes (Swoole / RoadRunner / workers); a
 * safe reset under PHP-FPM.
 */
function clearExtras(): void
{
    SeeContext::clear();
}

/**
 * File a bug onto the project's ops queue through the public intake (CLIENT
 * key — the `clientKey` configure() option, scope `tickets:public_create`).
 * Needs the bug_reports module and `guzzlehttp/guzzle`.
 *
 * ```php
 * Shipeasy\createBug([
 *     'title' => 'Checkout 500s on Safari',        // required
 *     'steps_to_reproduce' => 'Open the cart, tap the price row',
 *     'priority' => 'high',
 *     'tags' => ['ios', 'checkout'],
 * ]);
 * ```
 *
 * Returns the created ticket (CreatePublicTicketResponse), or null — after one
 * warning — when the bug_reports module is not configured. Throws on a
 * transport or validation failure, like the Admin client it wraps.
 *
 * @param array<string, mixed> $fields CreatePublicBugRequest fields.
 */
function createBug(array $fields, ?string $clientKey = null): mixed
{
    /** @var BugReports\BugReportsModule|null $m */
    $m = _bugReports('createBug');
    return $m?->createBug($fields, $clientKey);
}

/**
 * File a feature request (`title` required, `use_case`, `priority`, …) — same
 * key, module and return contract as {@see createBug()}.
 *
 * @param array<string, mixed> $fields CreatePublicFeatureRequestRequest fields.
 */
function createFeatureRequest(array $fields, ?string $clientKey = null): mixed
{
    /** @var BugReports\BugReportsModule|null $m */
    $m = _bugReports('createFeatureRequest');
    return $m?->createFeatureRequest($fields, $clientKey);
}

/** @internal The configured bug_reports module, or null after one warning. */
function _bugReports(string $fn): ?object
{
    $m = _requireGlobal($fn)->module(Modules::BUG_REPORTS);
    if ($m === null) {
        Modules::warnMissing(Modules::BUG_REPORTS, $fn);
    }
    return $m;
}

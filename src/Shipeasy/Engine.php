<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * The heavyweight Shipeasy engine: owns the API key, HTTP/blob cache, fetch,
 * overrides, track() and the see()/default-engine wiring. Construct it directly
 * for full control, or use the {@see configure()} + {@see Client} front door for
 * the ergonomic, user-bound flow.
 *
 * (Renamed from `Client` in 0.8.0 — `Client` is now the lightweight,
 * user-bound handle built via `new Client($user)`.)
 */
class Engine
{
    private const DEFAULT_BASE_URL = 'https://api.shipeasy.ai';
    // CDN origin serving the static loader scripts (/sdk/runtime.js,
    // /sdk/i18n/loader.js) — distinct from the edge API the blobs are fetched from.
    private const DEFAULT_CDN_BASE = 'https://cdn.shipeasy.ai';

    /**
     * The SDK's own version string, sent as `sdk_version` on see() error events.
     * This is the single runtime source of truth — keep it in sync with the
     * `version` field in composer.json (composer exposes no runtime constant).
     */
    public const VERSION = '0.29.0';

    private string $apiKey;
    private string $baseUrl;
    private string $env;
    /** SDK diagnostic log level (silent<error<warn<info<debug). Default 'warn'. */
    private string $logLevel;
    private ?array $flagsBlob = null;
    private ?array $expsBlob = null;
    private ?string $flagsEtag = null;
    private ?string $expsEtag = null;
    private bool $initialized = false;
    private bool $localMode = false;
    /**
     * Master network gate — false puts the SDK fully offline (no fetch, no
     * track, no exposure, no see() egress, no telemetry). Reads return in-code
     * defaults / overrides. `localMode` (test/offline snapshot mode) implies
     * offline too; this flag is the additional environment-derived gate for a
     * normal (keyed) engine running outside production. See {@see Env}.
     */
    private bool $offline = false;
    /** Opt-in: honour the unsigned dev-only `se_ov_dev` cookie (non-production only). */
    private bool $devOverrides = false;
    private ?bool $devOverridesActive = null;
    private Telemetry $telemetry;

    /**
     * Attribute names usable for targeting but never persisted in analytics
     * (LD/Statsig `privateAttributes`). The server evaluates locally, so these
     * never leave for evaluation at all; the only egress is /collect, and the
     * listed keys are stripped from every outbound track() payload.
     *
     * @var array<int, string>
     */
    private array $privateAttributes = [];

    /** Optional sticky-bucketing store; absent ⇒ deterministic eval. */
    private ?StickyBucketStore $stickyStore = null;

    /** @var array<string, bool> */
    private array $flagOverrides = [];
    /** @var array<string, mixed> */
    private array $configOverrides = [];
    /** @var array<string, array{group: string, params: mixed}> */
    private array $experimentOverrides = [];

    /** @var array<int, callable> change listeners, keyed by registration id */
    private array $changeListeners = [];
    private int $nextListenerId = 0;

    /**
     * SSR tag defaults, set from the configure() options. The tag helpers
     * (i18n / bootstrap / devtools) take every argument from here unless the
     * callsite passes one, so a template calls i18nScriptTag() instead of
     * repeating configuration. $clientKey is the PUBLIC client key — never the
     * server key, which must not reach a browser.
     */
    private ?string $clientKey = null;
    private ?string $profile = null;
    private ?string $projectId = null;
    private ?string $cdnBaseUrl = null;

    /** @var array<string, bool> missing-setting warnings already logged */
    private array $warnedTagSettings = [];

    /**
     * Seconds a fetched i18n strings blob is reused before t() / i18nLocale() /
     * i18nInlineData() fetch it again (configure() option `i18nCacheTtl`).
     * Under PHP-FPM the cache dies with the request anyway, so this only bounds
     * staleness in long-running runtimes (Swoole / RoadRunner / Octane).
     */
    private int $i18nCacheTtl = 60;

    /**
     * configure() option `renderKeysOnly`: t() returns the KEY verbatim so tests
     * and snapshots assert stable data. null ⇒ on when the process env is a test
     * env ({@see Env::isTestEnv()}), as in sdk-ruby / sdk-ts.
     */
    private ?bool $renderKeysOnly = null;

    /**
     * In-process i18n strings cache, keyed `sdkKey|profile`.
     *
     * @var array<string, array{blob: array<string, mixed>|null, expires: float}>
     */
    private array $i18nCache = [];

    /**
     * Per-process exposure dedup set (bounded; cleared at ~5000 entries). Keyed
     * `uid:experiment:group` so repeated assign() calls in one request/worker
     * emit one exposure. See {@see postExposure()}.
     *
     * @var array<string, bool>
     */
    private array $exposureSeen = [];

    /** Per-process spam guard for see() reports. */
    private SeeLimiter $seeLimiter;

    /**
     * Default engine backing the package-level Shipeasy\see()/seeViolation()/
     * controlFlowException() functions AND the user-bound {@see Client}. Last
     * constructed (or first {@see configure()}'d) wins — the server-SDK analog
     * of TS's shipeasy({key}) configure call.
     */
    private static ?Engine $default = null;

    /**
     * @param array<int, string> $privateAttributes Attribute names stripped from
     *        every outbound track() payload (LD/Statsig private attributes).
     * @param StickyBucketStore|null $stickyStore Sticky-bucketing store; when
     *        supplied, `universe()->assign()` locks a unit to its first-assigned
     *        variant (changing allocation %/weights won't re-bucket an enrolled
     *        unit — changing the experiment salt is the reshuffle lever). Absent
     *        ⇒ deterministic (fully backward compatible).
     * @param string|null $logLevel SDK diagnostic verbosity — one of 'silent',
     *        'error', 'warn', 'info', 'debug' (ordering silent<error<warn<info<
     *        debug; a message at level L is emitted iff configured >= L). null or
     *        an unknown value ⇒ 'warn'. Sets the process-wide {@see Logger} level.
     * @param bool $disableInternalErrorReporting Opt out of the internal
     *        self-monitoring channel that ships SDK-internal errors (the ones a
     *        fail-safe read swallows) to Shipeasy's OWN project — distinct from
     *        the customer-facing see() path. Default ON; forced OFF in
     *        local/test mode. See {@see InternalReport}.
     * @param bool|null $disableTelemetry Opt out of the per-evaluation usage
     *        telemetry beacon. null ⇒ environment-derived DEFAULT (on in
     *        production, off everywhere else). Pass true/false to force it.
     * @param bool|null $isNetworkEnabled Master switch for ALL outbound requests
     *        (blob fetch, track, exposure, see(), internal reporting AND
     *        telemetry). null ⇒ environment-derived DEFAULT: ON in production,
     *        OFF everywhere else (see {@see Env::isProductionEnv()}), so a
     *        local/dev/CI run never phones home unless it opts in. Pass true/false
     *        to force it. When off the engine is fully offline: reads return
     *        in-code defaults / overrides and nothing is sent.
     */
    public function __construct(
        string $apiKey,
        ?string $baseUrl = null,
        string $env = 'prod',
        ?bool $disableTelemetry = null,
        ?string $telemetryUrl = null,
        array $privateAttributes = [],
        ?StickyBucketStore $stickyStore = null,
        ?string $logLevel = null,
        bool $disableInternalErrorReporting = false,
        ?bool $isNetworkEnabled = null
    ) {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl ?? self::DEFAULT_BASE_URL, '/');
        $this->env = $env;
        $this->privateAttributes = array_values($privateAttributes);
        $this->stickyStore = $stickyStore;
        // Diagnostic log level. Default 'warn'; drive the leveled Logger from it.
        $this->logLevel = $logLevel ?? 'warn';
        Logger::setLevel($this->logLevel);
        // Environment-derived egress defaults. ON in production, OFF everywhere
        // else — so an app embedding the SDK is quiet on a dev machine / CI
        // unless it opts in. An explicit $isNetworkEnabled / $disableTelemetry
        // always wins. See Env::isProductionEnv().
        $prod = Env::isProductionEnv($env);
        // Master network gate. Explicit $isNetworkEnabled wins; else default to
        // prod-on. localMode (set post-construction by forTesting/fromSnapshot)
        // forces offline regardless.
        $this->offline = !($isNetworkEnabled ?? $prod);
        // Per-evaluation usage telemetry. Honour an explicit disableTelemetry;
        // else default to prod-on (off outside production). Forced off whenever
        // the master network gate is off.
        $telemetryDisabled = $this->offline || ($disableTelemetry ?? !$prod);
        $this->telemetry = new Telemetry(
            $telemetryUrl ?? Telemetry::DEFAULT_TELEMETRY_URL,
            $apiKey,
            'server',
            $env,
            $telemetryDisabled
        );
        $this->seeLimiter = new SeeLimiter();
        // Register as the default engine backing the package-level see() funcs
        // and the user-bound Client (last constructed wins — the server-SDK
        // analog of TS's shipeasy({key})). configure() uses setDefaultIfAbsent()
        // for first-config-wins idempotency instead.
        self::setDefault($this);
        // Wire the internal self-monitoring channel (SDK bugs shipped to
        // Shipeasy's OWN project, not the consumer's). ON by default; the caller
        // can opt out; forced OFF in local/test mode (see forTesting() /
        // fromSnapshot(), which set localMode after construction) and whenever
        // the master network gate is off.
        InternalReport::setContext('server', self::VERSION, !$disableInternalErrorReporting && !$this->offline);
        // When the master network gate is off (but not test/snapshot mode), seed
        // empty blobs and mark initialized so getters read from overrides / code
        // defaults instead of returning CLIENT_NOT_READY. init()/refresh() and
        // every egress path are no-ops. Mirrors the TS SDK's offline seeding.
        if ($this->offline) {
            $this->flagsBlob ??= ['gates' => [], 'configs' => [], 'killswitches' => []];
            $this->expsBlob ??= ['experiments' => [], 'universes' => []];
            $this->initialized = true;
        }
    }

    /**
     * Register the engine backing the package-level Shipeasy\see() functions and
     * the user-bound {@see Client}. Called automatically from the constructor
     * (last wins); also callable explicitly. Mirrors the Python
     * set_default_client / TS shipeasy({key}).
     */
    public static function setDefault(Engine $engine): void
    {
        self::$default = $engine;
    }

    /**
     * Register $engine as the default ONLY if none is set yet (first wins).
     * Used by {@see configure()} for its first-config-wins idempotency.
     */
    public static function setDefaultIfAbsent(Engine $engine): void
    {
        if (self::$default === null) {
            self::$default = $engine;
        }
    }

    /** The current default engine, or null if none has been constructed. */
    public static function getDefault(): ?Engine
    {
        return self::$default;
    }

    /**
     * Process-wide configure: build (first-config-wins) the single global
     * {@see Engine} from $apiKey + engine options, store the optional
     * $attributes transform used by every {@see Client}, and fire the one-shot
     * fetch (initOnce) fire-and-forget so `new Client($user)->getFlag(...)`
     * resolves against real rules without an explicit init call.
     *
     * Long-running runtimes may instead keep the returned Engine and call its
     * init()/refresh() on a schedule.
     *
     * @param string $apiKey The Shipeasy **server** key.
     * @param callable|null $attributes Transform from the customer's own user
     *        object to the Shipeasy attribute map (`['user_id' => ..., ...]`).
     *        Default = identity (the user object IS the attribute map).
     * @param array<string, mixed> $opts Extra Engine options: baseUrl, env,
     *        disableTelemetry, telemetryUrl, privateAttributes, stickyStore,
     *        logLevel, disableInternalErrorReporting.
     */
    public static function configure(string $apiKey, ?callable $attributes = null, array $opts = []): Engine
    {
        // First-config-wins: if an engine was already configured, reuse it and
        // only (re)set the attributes transform when one was supplied.
        $existing = self::getDefault();
        if ($existing !== null) {
            if ($attributes !== null) {
                self::$attributesTransform = $attributes;
            }
            return $existing;
        }

        $engine = new self(
            $apiKey,
            $opts['baseUrl'] ?? null,
            $opts['env'] ?? 'prod',
            // Leave null when the caller didn't pass it so the environment-derived
            // default applies (on in prod, off elsewhere). An explicit value wins.
            isset($opts['disableTelemetry']) ? (bool) $opts['disableTelemetry'] : null,
            $opts['telemetryUrl'] ?? null,
            $opts['privateAttributes'] ?? [],
            $opts['stickyStore'] ?? null,
            $opts['logLevel'] ?? null,
            (bool) ($opts['disableInternalErrorReporting'] ?? false),
            isset($opts['isNetworkEnabled']) ? (bool) $opts['isNetworkEnabled'] : null,
        );
        // SSR tag defaults (clientKey / profile / projectId / cdnBaseUrl) so the
        // tag helpers can be called with no arguments.
        $engine->applyTagOptions($opts);
        $engine->setDevOverrides((bool) ($opts['devOverrides'] ?? false));
        self::setDefaultIfAbsent($engine);
        self::$attributesTransform = $attributes;

        // One-shot fetch, fire-and-forget — never let a transient fetch failure
        // break configure().
        try {
            $engine->initOnce();
        } catch (\Throwable $e) {
            // Evaluations will return defaults until a later init()/refresh().
            Logger::warn('configure(): initial fetch failed, reads return defaults until refresh — ' . $e->getMessage());
        }

        return $engine;
    }

    /**
     * REPLACE the process-wide engine + attributes transform. Unlike
     * {@see configure()} (first-config-wins), the configureFor* siblings replace
     * so a test suite can reconfigure between cases.
     *
     * @param array<string, mixed> $opts seeds: attributes, flags, configs,
     *        experiments (see {@see configureForTesting()}).
     */
    private static function installGlobal(Engine $engine, array $opts): Engine
    {
        $engine->applyTagOptions($opts);
        $engine->setDevOverrides((bool) ($opts['devOverrides'] ?? false));
        foreach (($opts['flags'] ?? []) as $name => $value) {
            $engine->overrideFlag((string) $name, (bool) $value);
        }
        foreach (($opts['configs'] ?? []) as $name => $value) {
            $engine->overrideConfig((string) $name, $value);
        }
        foreach (($opts['experiments'] ?? []) as $name => $spec) {
            // spec is [group, params].
            [$group, $params] = $spec;
            $engine->overrideExperiment((string) $name, $group, $params);
        }
        self::$default = $engine;
        self::$attributesTransform = $opts['attributes'] ?? null;
        return $engine;
    }

    /**
     * Configure Shipeasy in **test mode** — a drop-in sibling of {@see configure()}
     * with no network, ever (no api key needed). Seed the values your code under
     * test should see, then read them through the ordinary `new Client($user)`:
     *
     * ```php
     * Engine::configureForTesting(['flags' => ['new_checkout' => true]]);
     * (new Client(['user_id' => 'u_1']))->getFlag('new_checkout'); // true
     * ```
     *
     * Replaces any previously-configured engine. Seeds: `attributes` (transform),
     * `flags` (`name => bool`), `configs` (`name => value`), `experiments`
     * (`name => [group, params]`).
     *
     * @param array<string, mixed> $opts
     */
    public static function configureForTesting(array $opts = []): self
    {
        return self::installGlobal(self::forTesting($opts['stickyStore'] ?? null), $opts);
    }

    /**
     * Configure Shipeasy **offline** — evaluate the REAL rules from an in-memory
     * snapshot or a JSON file, with no network. Provide exactly one source:
     * `path` (a JSON file `{"flags":...,"experiments":...}`) or `snapshot`
     * (`['flags' => [...], 'experiments' => [...]]`). Optional `flags`/`configs`/
     * `experiments` overrides layer on top. Replaces any previously-configured
     * engine.
     *
     * @param array<string, mixed> $opts
     */
    public static function configureForOffline(array $opts = []): self
    {
        if (isset($opts['path'])) {
            $engine = self::fromFile((string) $opts['path'], $opts['stickyStore'] ?? null);
        } elseif (isset($opts['snapshot']) && is_array($opts['snapshot'])) {
            $snap = $opts['snapshot'];
            $engine = self::fromSnapshot(
                is_array($snap['flags'] ?? null) ? $snap['flags'] : [],
                is_array($snap['experiments'] ?? null) ? $snap['experiments'] : [],
                $opts['stickyStore'] ?? null,
            );
        } else {
            throw new \InvalidArgumentException(
                'configureForOffline requires either a "path" or a "snapshot" option'
            );
        }
        return self::installGlobal($engine, $opts);
    }

    /**
     * The package-global attributes transform applied by every {@see Client}
     * constructor. null ⇒ identity (the user array IS the attribute map).
     *
     * @var callable|null
     */
    private static $attributesTransform = null;

    /**
     * Apply the configured attributes transform to the customer's user object,
     * returning the Shipeasy attribute map. Identity when no transform is set.
     *
     * @param array<string, mixed>|object $user
     * @return array<string, mixed>
     */
    public static function applyAttributes(array|object $user): array
    {
        $fn = self::$attributesTransform;
        $mapped = $fn !== null ? $fn($user) : $user;
        if (is_object($mapped)) {
            $mapped = (array) $mapped;
        }
        if (!is_array($mapped)) {
            throw new \RuntimeException(
                'Shipeasy attributes transform must return an array (attribute map)'
            );
        }
        return $mapped;
    }

    /** @internal Reset global engine + transform. Test-only seam. */
    public static function resetForTesting(): void
    {
        self::$default = null;
        self::$attributesTransform = null;
    }

    /**
     * Build a no-network client for tests. Telemetry is disabled, no API key is
     * required, the client is marked initialized so init()/initOnce() never
     * fetch, and track() is a no-op. Seed evaluations with overrideFlag(),
     * overrideConfig(), and overrideExperiment(). Mirrors the cross-SDK test
     * utility contract (Statsig-style local overrides).
     */
    public static function forTesting(?StickyBucketStore $stickyStore = null): self
    {
        $c = new self('', null, 'prod', true, null, [], $stickyStore);
        $c->localMode = true;
        $c->initialized = true;
        // Test mode never sends events — keep the internal channel inert too.
        InternalReport::setContext('server', self::VERSION, false);
        return $c;
    }

    /**
     * Build an offline client backed by a JSON snapshot file. The file holds
     * `{ "flags": <body of /sdk/flags>, "experiments": <body of /sdk/experiments> }`.
     * The returned client never touches the network: init()/initOnce()/track()
     * are no-ops and telemetry is off, but evaluations run the real eval against
     * the snapshot (overrides apply on top). Useful for edge/air-gapped hosts
     * that ship a baked blob, or for reproducible CI.
     */
    public static function fromFile(string $path, ?StickyBucketStore $stickyStore = null): self
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("fromFile: cannot read $path");
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("fromFile: invalid JSON in $path");
        }
        $flags = is_array($data['flags'] ?? null) ? $data['flags'] : [];
        $experiments = is_array($data['experiments'] ?? null) ? $data['experiments'] : [];
        return self::fromSnapshot($flags, $experiments, $stickyStore);
    }

    /**
     * Build an offline client from already-decoded blobs. $flags is the body of
     * /sdk/flags (with `gates`/`configs`) and $experiments is the body of
     * /sdk/experiments (with `experiments`/`universes`). No network, telemetry
     * off, marked initialized; evaluations run against the snapshot.
     */
    public static function fromSnapshot(array $flags, array $experiments, ?StickyBucketStore $stickyStore = null): self
    {
        $c = new self('', null, 'prod', true, null, [], $stickyStore);
        $c->localMode = true;
        $c->initialized = true;
        $c->flagsBlob = $flags;
        $c->expsBlob = $experiments;
        // Offline/test mode never sends events — keep the internal channel inert.
        InternalReport::setContext('server', self::VERSION, false);
        return $c;
    }

    /**
     * PHP-FPM style: fetch once per request, no background timer. Long-running
     * runtimes (Swoole, RoadRunner, CLI workers) should call this from a
     * scheduled task instead — PHP has no thread-based polling primitive.
     */
    public function initOnce(): void
    {
        if ($this->localMode || $this->offline) return; // test/offline never fetches
        if ($this->initialized) return;
        $this->fetchAll();
        $this->initialized = true;
    }

    /** Alias for initOnce(). PHP has no background poll. */
    public function init(): void { $this->initOnce(); }

    public function destroy(): void { /* no-op */ }

    /**
     * Force getFlag($name) to return $value, regardless of the fetched blob.
     * Usable on any client; primarily for tests. Clear with clearOverrides().
     */
    public function overrideFlag(string $name, bool $value): void
    {
        $this->flagOverrides[$name] = $value;
    }

    /** Force getConfig($name) to return $value. */
    public function overrideConfig(string $name, mixed $value): void
    {
        $this->configOverrides[$name] = $value;
    }

    /**
     * Force the experiment $name to assign the given group + params. Surfaces
     * through `universe($name)->assign()` when the experiment exists in the
     * loaded blob (the override params are merged over the universe defaults).
     */
    public function overrideExperiment(string $name, string $group, mixed $params): void
    {
        $this->experimentOverrides[$name] = ['group' => $group, 'params' => $params];
    }

    /**
     * The project's override verify key + key id from the last /sdk/flags
     * response (`overrideKey`, `overrideKeyId`), or null when the platform did
     * not serve them (overrides are then never trusted).
     *
     * @internal
     * @return array{0: string, 1: string}|null [encodedKey, keyId]
     */
    public function overrideKeyInfo(): ?array
    {
        $k = $this->flagsBlob['overrideKey'] ?? null;
        $id = $this->flagsBlob['overrideKeyId'] ?? null;
        return is_string($k) && $k !== '' && is_string($id) && $id !== '' ? [$k, $id] : null;
    }

    /** Opt in/out of the dev-only `se_ov_dev` cookie (`devOverrides` configure option). */
    public function setDevOverrides(bool $on): void
    {
        $this->devOverrides = $on;
        $this->devOverridesActive = null;
    }

    /**
     * True only when `devOverrides` is on AND the process is non-production
     * (test/offline-snapshot mode counts as non-production). When on in a
     * production process it is ignored with ONE warning.
     *
     * @internal
     */
    public function devOverridesActive(): bool
    {
        if ($this->devOverridesActive !== null) {
            return $this->devOverridesActive;
        }
        if (!$this->devOverrides) {
            return $this->devOverridesActive = false;
        }
        if (!$this->localMode && Env::isProductionEnv($this->env)) {
            Logger::warn("devOverrides is enabled but this is a production process — ignoring the se_ov_dev cookie");
            return $this->devOverridesActive = false;
        }
        return $this->devOverridesActive = true;
    }

    /** Drop all flag/config/experiment overrides. */
    public function clearOverrides(): void
    {
        $this->flagOverrides = [];
        $this->configOverrides = [];
        $this->experimentOverrides = [];
    }

    /**
     * Register a callback fired whenever the client refreshes its data with a
     * NEW server response (a 200 from a subsequent initOnce()/refresh(), never a
     * 304 and never in localMode). Returns an unsubscribe callable; call it to
     * remove the listener.
     *
     * NOTE: PHP is request-scoped and this SDK runs no background poll thread,
     * so under classic PHP-FPM the client is rebuilt per request and a listener
     * will not fire on its own. Change listeners are mainly relevant to
     * long-running runtimes (Swoole, RoadRunner, queue/CLI workers) that keep a
     * client alive across requests and call refresh() on a schedule.
     */
    public function onChange(callable $fn): callable
    {
        $id = $this->nextListenerId++;
        $this->changeListeners[$id] = $fn;
        return function () use ($id): void {
            unset($this->changeListeners[$id]);
        };
    }

    /**
     * Re-fetch the blobs and fire change listeners if new data (a 200, not a
     * 304) was applied. No-op in localMode. Long-running hosts call this on a
     * schedule; PHP-FPM hosts typically just rely on per-request init().
     */
    public function refresh(): void
    {
        if ($this->localMode || $this->offline) return;
        $this->fetchAll();
    }

    /** Notify listeners that fetched data changed. Never throws. */
    private function fireChange(): void
    {
        foreach ($this->changeListeners as $fn) {
            try {
                $fn();
            } catch (\Throwable) {
                // A listener must never break a refresh.
            }
        }
    }

    /**
     * Evaluate a flag, returning $default ONLY when the flag cannot be
     * evaluated — i.e. the client is not initialized (CLIENT_NOT_READY) or the
     * gate is not in the blob (FLAG_NOT_FOUND). A flag that evaluates to false
     * (off/no-match) returns false, not the default.
     */
    public function getFlag(string $name, array $user, bool $default = false): bool
    {
        try {
            $d = $this->getFlagDetail($name, $user);
            if ($d->reason === FlagDetail::CLIENT_NOT_READY || $d->reason === FlagDetail::FLAG_NOT_FOUND) {
                return $default;
            }
            return $d->value;
        } catch (\Throwable $e) {
            // A runtime read must never throw into the caller — fall back to the
            // documented default.
            Logger::error("getFlag('$name'): unexpected error, returning default — " . $e->getMessage());
            InternalReport::report('getFlag', $e);
            return $default;
        }
    }

    /**
     * Evaluate a flag and report why it resolved that way. The reason is one of
     * the FlagDetail constants. The "gate" telemetry beacon fires exactly once
     * per call (steps 2–5), never for a local override. The reason is computed
     * at this boundary without changing the canonical Eval_::evalGate.
     */
    public function getFlagDetail(string $name, array $user): FlagDetail
    {
        try {
            // 1. Override — short-circuit before telemetry, like getFlag's old path.
            if (array_key_exists($name, $this->flagOverrides)) {
                return new FlagDetail($this->flagOverrides[$name], FlagDetail::OVERRIDE);
            }
            // 1b. Signed DevTools cookie override (request-scoped), below programmatic.
            $ov = RequestOverrides::current($this);
            if ($ov !== null && array_key_exists($name, $ov['gates']) && is_bool($ov['gates'][$name])) {
                return new FlagDetail($ov['gates'][$name], FlagDetail::OVERRIDE);
            }

            $this->telemetry->emit('gate', $name);

            // 2. Not initialized — the blob was never fetched.
            if (!$this->initialized) {
                return new FlagDetail(false, FlagDetail::CLIENT_NOT_READY);
            }

            // 3. Gate not present in the blob.
            $gate = $this->flagsBlob['gates'][$name] ?? null;
            if ($gate === null) {
                return new FlagDetail(false, FlagDetail::FLAG_NOT_FOUND);
            }

            // 4. Gate present but disabled (mirrors evalGate's `enabled` read).
            $enabled = ($gate['enabled'] ?? null) === true || ($gate['enabled'] ?? null) === 1;
            if (!$enabled) {
                return new FlagDetail(false, FlagDetail::OFF);
            }

            // 5. Run the canonical eval; reason follows the result.
            $value = Eval_::evalGate($gate, self::withAnonId($user));
            return new FlagDetail($value, $value ? FlagDetail::RULE_MATCH : FlagDetail::DEFAULT);
        } catch (\Throwable $e) {
            // Defensive: a malformed blob or unexpected eval error must never
            // escape a runtime read — report false / CLIENT_NOT_READY.
            Logger::error("getFlagDetail('$name'): unexpected error, treating as unevaluable — " . $e->getMessage());
            InternalReport::report('getFlagDetail', $e);
            return new FlagDetail(false, FlagDetail::CLIENT_NOT_READY);
        }
    }

    /**
     * Default anonymous_id to the request's __se_anon_id (resolved by
     * Identity::ensure()) when the caller passed no explicit unit. A
     * caller-supplied user_id/anonymous_id always wins; a no-op if ensure()
     * never ran.
     */
    public static function withBoundAnonId(array $user): array
    {
        return self::withAnonId($user);
    }

    private static function withAnonId(array $user): array
    {
        $hasUnit = (isset($user['user_id']) && $user['user_id'] !== '')
            || (isset($user['anonymous_id']) && $user['anonymous_id'] !== '');
        if (!$hasUnit && ($anon = Identity::current()) !== null) {
            $user['anonymous_id'] = $anon;
        }
        return $user;
    }

    /**
     * Read a dynamic config value, returning $default when the config key is
     * absent (not in the blob, or the client is not initialized).
     */
    public function getConfig(string $name, mixed $default = null): mixed
    {
        try {
            if (array_key_exists($name, $this->configOverrides)) {
                return $this->configOverrides[$name];
            }
            $ov = RequestOverrides::current($this);
            if ($ov !== null && array_key_exists($name, $ov['configs'])) {
                return $ov['configs'][$name];
            }
            $this->telemetry->emit('config', $name);
            if (!isset($this->flagsBlob['configs'][$name]) || !array_key_exists('value', $this->flagsBlob['configs'][$name])) {
                return $default;
            }
            return $this->flagsBlob['configs'][$name]['value'];
        } catch (\Throwable $e) {
            Logger::error("getConfig('$name'): unexpected error, returning default — " . $e->getMessage());
            InternalReport::report('getConfig', $e);
            return $default;
        }
    }

    /**
     * Read a kill switch's boolean state from the flags blob. Returns the
     * killswitch's top-level `killed` value, or — when $switchKey is supplied —
     * the per-key override under `switches[$switchKey]` (falling back to
     * `killed` when that named switch is absent). Returns false when the
     * killswitch is not in the blob or the engine is not initialized.
     *
     * Kill switches ship in the flags blob's `killswitches` map (the published
     * `@shipeasy/sdk` reads top-level `killed`/`switches`); their effect is also
     * folded into gate evaluation, so getFlag already honours an active kill.
     */
    public function getKillswitch(string $name, ?string $switchKey = null): bool
    {
        try {
            if ($switchKey === null) {
                // Signed DevTools override: gates cover kill switches (whole-switch read only).
                $ov = RequestOverrides::current($this);
                if ($ov !== null && array_key_exists($name, $ov['gates']) && is_bool($ov['gates'][$name])) {
                    return $ov['gates'][$name];
                }
            }
            if (!$this->initialized) {
                return false;
            }
            $entry = $this->flagsBlob['killswitches'][$name] ?? null;
            if (!is_array($entry)) {
                return false;
            }
            if ($switchKey !== null && is_array($entry['switches'] ?? null)
                && array_key_exists($switchKey, $entry['switches'])) {
                return (bool) $entry['switches'][$switchKey];
            }
            return (bool) ($entry['killed'] ?? false);
        } catch (\Throwable $e) {
            Logger::error("getKillswitch('$name'): unexpected error, treating as not killed — " . $e->getMessage());
            InternalReport::report('getKillswitch', $e);
            return false;
        }
    }

    /**
     * Evaluate one experiment by name for $user — override → full classify
     * pipeline (targeting → universe holdout → holdout gate → sticky →
     * allocation → group), merging the universe defaults under the assigned
     * variant. Internal: the public surface is `universe($name)->assign($user)`.
     * Reused by the SSR {@see evaluate()} bootstrap (keyed by experiment name)
     * and by {@see assignUniverse()}.
     */
    private function evalExperimentByName(string $name, ?array $exp, array $user): ExperimentResult
    {
        if (isset($this->experimentOverrides[$name])) {
            $o = $this->experimentOverrides[$name];
            $universeName = is_array($exp) ? ($exp['universe'] ?? null) : null;
            $universe = is_string($universeName) ? ($this->expsBlob['universes'][$universeName] ?? null) : null;
            $paramDefaults = Eval_::paramDefaultsFromSchema(
                is_array($universe) ? ($universe['param_schema'] ?? null) : null
            );
            return new ExperimentResult(true, $o['group'], Eval_::mergeParams($paramDefaults, $o['params']));
        }
        // Signed DevTools cookie override: force the group, params from the blob's variant.
        $ov = RequestOverrides::current($this);
        if ($ov !== null && isset($ov['exps'][$name]) && is_string($ov['exps'][$name])) {
            $group = $ov['exps'][$name];
            $universeName = is_array($exp) ? ($exp['universe'] ?? null) : null;
            $universe = is_string($universeName) ? ($this->expsBlob['universes'][$universeName] ?? null) : null;
            $paramDefaults = Eval_::paramDefaultsFromSchema(
                is_array($universe) ? ($universe['param_schema'] ?? null) : null
            );
            $variantParams = null;
            foreach ((is_array($exp) ? ($exp['groups'] ?? []) : []) as $g) {
                if (is_array($g) && (string) ($g['name'] ?? '') === $group) {
                    $variantParams = $g['params'] ?? null;
                    break;
                }
            }
            return new ExperimentResult(true, $group, Eval_::mergeParams($paramDefaults, $variantParams));
        }
        return Eval_::evalExperiment(
            $exp,
            $this->flagsBlob,
            $this->expsBlob,
            $user,
            $this->stickyStore,
            $name
        );
    }

    /**
     * Assign $user within $universeName. A universe is a mutual-exclusion pool,
     * so a unit lands in **at most one** experiment; the returned
     * {@see Assignment} exposes the variant + resolved params and auto-logs a
     * single exposure when enrolled. An un-enrolled unit still resolves `get()`
     * to the universe defaults. Never throws. This is the sole experiment read
     * path (there is no `getExperiment` — a caller asks a universe, not an
     * experiment).
     *
     * @param array<string, mixed> $user
     */
    public function assignUniverse(string $universeName, array $user): Assignment
    {
        try {
            $this->telemetry->emit('experiment', $universeName);
            $user = self::withAnonId($user);
            $universe = $this->expsBlob['universes'][$universeName] ?? null;
            $paramDefaults = Eval_::paramDefaultsFromSchema(
                is_array($universe) ? ($universe['param_schema'] ?? null) : null
            );
            $notEnrolled = fn (): Assignment => new Assignment(null, null, $paramDefaults ?? []);
            if (!is_array($this->expsBlob)) return $notEnrolled();

            // Candidate running experiments in this universe. Deterministic order:
            // pool-slice offset asc (slices are disjoint so ≤1 matches under
            // pooling), then name. A universe-held-out or unallocated unit falls
            // through to the defaults-only handle.
            $candidates = [];
            foreach (($this->expsBlob['experiments'] ?? []) as $name => $exp) {
                if (!is_array($exp)) continue;
                if (($exp['universe'] ?? null) !== $universeName) continue;
                if (($exp['status'] ?? null) !== 'running') continue;
                $candidates[] = [(string) $name, $exp];
            }
            usort($candidates, function (array $a, array $b): int {
                $offA = (int) ($a[1]['poolOffsetBp'] ?? 0);
                $offB = (int) ($b[1]['poolOffsetBp'] ?? 0);
                return $offA <=> $offB ?: strcmp($a[0], $b[0]);
            });

            foreach ($candidates as [$name, $exp]) {
                $r = $this->evalExperimentByName($name, $exp, $user);
                if ($r->inExperiment) {
                    $params = is_array($r->params) ? $r->params : [];
                    $group = $r->group;
                    // On-read exposure (spec step 7): defer the single exposure
                    // to the first param read via the callback, instead of
                    // firing it here at assign time.
                    return new Assignment(
                        $name,
                        $group,
                        $params,
                        function () use ($user, $name, $group): void {
                            $this->postExposure($user, $name, $group);
                        },
                    );
                }
                // "holdout"/"out": try the next candidate — under pooling only one
                // slice can match, so the loop lands on the winner (or falls out).
            }
            return $notEnrolled();
        } catch (\Throwable $e) {
            // A user-supplied StickyBucketStore or a malformed blob must never
            // throw an assignment into the caller — report the safe not-enrolled
            // result.
            Logger::error("assignUniverse('$universeName'): unexpected error, returning not-enrolled — " . $e->getMessage());
            InternalReport::report('assignUniverse', $e);
            return new Assignment(null, null, []);
        }
    }

    /**
     * The universe-first experiment read entry point:
     * `$engine->universe('checkout')->assign($user)`. Returns a reusable handle
     * bound to one universe; `assign($user)` picks the ≤1 experiment the unit is
     * pooled into and auto-logs a single exposure. See {@see assignUniverse()}.
     */
    public function universe(string $name): UniverseHandle
    {
        return new UniverseHandle($this, $name);
    }

    /**
     * Batch-evaluate every loaded gate, config and experiment for $user into a
     * bootstrap payload (`['flags' => ..., 'configs' => ..., 'experiments' =>
     * ..., 'killswitches' => ...]`) keyed to match the browser SDK's
     * window.__SE_BOOTSTRAP shape. Local overrides win. Killswitches are folded
     * into per-gate evaluation, so the standalone `killswitches` map is empty
     * for this SDK. No telemetry (a batch evaluate is not a per-flag exposure).
     */
    public function evaluate(array $user): array
    {
        $user = self::withAnonId($user);

        $flags = [];
        foreach (($this->flagsBlob['gates'] ?? []) as $name => $gate) {
            $flags[$name] = array_key_exists($name, $this->flagOverrides)
                ? $this->flagOverrides[$name]
                : Eval_::evalGate($gate, $user);
        }

        $configs = [];
        foreach (($this->flagsBlob['configs'] ?? []) as $name => $entry) {
            $configs[$name] = array_key_exists($name, $this->configOverrides)
                ? $this->configOverrides[$name]
                : ($entry['value'] ?? null);
        }

        // Per-universe param defaults so the client can resolve
        // `universe(name).get()` to a default even when the unit is not enrolled
        // anywhere in the universe.
        $universes = [];
        $experiments = [];
        foreach (($this->expsBlob['experiments'] ?? []) as $name => $exp) {
            $uniName = is_array($exp) ? ($exp['universe'] ?? null) : null;
            if (is_string($uniName) && !array_key_exists($uniName, $universes)) {
                $universe = $this->expsBlob['universes'][$uniName] ?? null;
                $defaults = Eval_::paramDefaultsFromSchema(
                    is_array($universe) ? ($universe['param_schema'] ?? null) : null
                );
                $universes[$uniName] = ['defaults' => (object) ($defaults ?? [])];
            }
            $r = $this->evalExperimentByName($name, is_array($exp) ? $exp : null, $user);
            $entry = [
                'inExperiment' => $r->inExperiment,
                'group' => $r->group,
                'params' => $r->inExperiment ? (is_array($r->params) ? $r->params : []) : ($r->params ?? []),
            ];
            if (is_string($uniName)) {
                $entry['universe'] = $uniName;
            }
            $experiments[$name] = $entry;
        }

        return [
            'flags' => (object) $flags,
            'configs' => (object) $configs,
            'experiments' => (object) $experiments,
            'killswitches' => (object) [],
            'universes' => (object) $universes,
        ];
    }

    /**
     * Return the cross-platform SSR bootstrap <script> tag for a request:
     * /sdk/runtime.js reads its data-* attributes, installs window.shipeasy,
     * republishes window.__SE_BOOTSTRAP for the npm client SDK and writes the
     * anon cookie. No key is embedded.
     *
     * $opts: ['anonId' => string, 'i18nProfile' => 'en:prod', 'baseUrl' => '...'].
     */
    public function bootstrapScriptTag(array $user = [], array $opts = []): string
    {
        $payload = $this->evaluate($user);
        $base = self::cdnBase($opts['baseUrl'] ?? $this->cdnBaseUrl);
        $profile = $opts['i18nProfile'] ?? $this->profile ?? 'en:prod';
        $attrs = [
            'data-se-bootstrap',
            'data-se-boot',
            self::attr('data-flags', json_encode($payload['flags'])),
            self::attr('data-configs', json_encode($payload['configs'])),
            self::attr('data-experiments', json_encode($payload['experiments'])),
            self::attr('data-killswitches', json_encode($payload['killswitches'])),
            self::attr('data-i18n-profile', $profile),
            self::attr('data-api-url', $base),
        ];
        if (!empty($opts['anonId'])) {
            $attrs[] = self::attr('data-anon-id', $opts['anonId']);
        }
        // Carry the server-identified user so the browser SDK adopts the same
        // identity on first paint — killing the anon->identified flip. Only the
        // identified traits ride here; anonymous_id already rides data-anon-id.
        $dataUser = self::identityAttrs($user);
        if ($dataUser !== null) {
            $attrs[] = self::attr('data-user', $dataUser);
        }
        $src = htmlspecialchars($base . '/sdk/runtime.js', ENT_QUOTES);
        return '<script src="' . $src . '" ' . implode(' ', $attrs) . '></script>';
    }

    /**
     * Return the i18n loader <script> tag. The loader fetches translations for
     * the profile using the PUBLIC client key (safe to embed in HTML).
     *
     * Every argument is OPTIONAL and falls back to what configure() set:
     * $clientKey to the configured `clientKey`, $profile to `profile`,
     * $opts['baseUrl'] to `cdnBaseUrl`. $opts['hideUntilReady'] (default false)
     * adds `data-hide-until-ready="true"` (the loader hides the page until the
     * strings are applied).
     */
    public function i18nScriptTag(?string $clientKey = null, ?string $profile = null, array $opts = []): string
    {
        $base = self::cdnBase($opts['baseUrl'] ?? $this->cdnBaseUrl);
        $key = $clientKey ?? $this->clientKey ?? '';
        $this->warnMissingTagSetting('i18nScriptTag', 'clientKey', $key);
        $src = htmlspecialchars($base . '/sdk/i18n/loader.js', ENT_QUOTES);
        // Explicit close tag: HTML has no self-closing <script/> — the parser
        // would swallow everything up to the next </script>.
        return '<script src="' . $src . '" '
            . self::attr('data-key', $key) . ' '
            . self::attr('data-profile', $this->i18nProfile($profile))
            . (!empty($opts['hideUntilReady']) ? ' data-hide-until-ready="true"' : '')
            . '></script>';
    }

    /**
     * The profile's published strings blob — `['locale' => 'ru', 'strings' =>
     * [key => value]]` (`locale` only when the CDN sent one) — or null when it
     * cannot be had: offline / test mode, no key, network or HTTP failure. Never
     * throws; a failure is logged at warn.
     *
     * Fetched from `{cdnBaseUrl}/sdk/i18n/strings?profile=…` with the PUBLIC
     * client key (falling back to the server key, which the route also accepts
     * for server-side use — it rides a request header, never the page), and
     * cached in-process per (key, profile) for `i18nCacheTtl` seconds.
     *
     * @return array{locale?: string, strings: array<string, string>}|null
     */
    public function i18nLabels(?string $profile = null): ?array
    {
        $profile = $this->i18nProfile($profile);
        // Test / offline / network-gated engines never fetch: t() renders keys.
        if ($this->localMode || $this->offline) {
            return null;
        }
        $key = ($this->clientKey ?? '') !== '' ? (string) $this->clientKey : $this->apiKey;
        if ($key === '') {
            $this->warnMissingTagSetting('i18nLabels', 'clientKey', $key);
            return null;
        }
        $cacheKey = $key . '|' . $profile;
        $now = microtime(true);
        $hit = $this->i18nCache[$cacheKey] ?? null;
        if ($hit !== null && $hit['expires'] > $now) {
            return $hit['blob'];
        }

        $blob = null;
        try {
            $blob = $this->fetchI18nStrings($profile, $key);
        } catch (\Throwable $e) {
            Logger::warn("i18nLabels('$profile'): failed to fetch strings — " . $e->getMessage());
        }
        if ($blob === null) {
            // Keep serving a stale copy rather than regressing a page to raw keys
            // on a CDN blip; remember the failure briefly either way so a page
            // with a hundred t() calls doesn't wait out a hundred timeouts.
            $stale = $hit['blob'] ?? null;
            $this->storeI18n($cacheKey, $stale, $now + min($this->i18nCacheTtl, 10));
            return $stale;
        }
        $this->storeI18n($cacheKey, $blob, $now + $this->i18nCacheTtl);
        return $blob;
    }

    /**
     * Server-side translate — the PHP twin of sdk-ts's `i18n.t(key, fallback,
     * vars)` / sdk-ruby's `Shipeasy::I18n.t`. Never throws.
     *
     *  - `renderKeysOnly` (default: test env), and an offline / test-mode engine
     *    (nothing can be fetched by design), return $key verbatim.
     *  - A missing key, or a profile whose strings can't be fetched, renders
     *    $fallback — through the same interpolation and plural rules — or, with
     *    no fallback, the key.
     *  - Plurals: a numeric `count` tries `key.<category>` (zero/one/two/few/many/
     *    other, CLDR cardinal rules for the blob's locale), then `key.other`,
     *    then `key`.
     *  - `{{var}}` interpolation, then ICU `{count, plural, =0 {…} one {# …}
     *    other {# …}}` blocks (exact `=N` beats the category; `#` is the count).
     *
     * An array in the $fallback position is taken as the variables (Ruby's
     * trick), so `t('k', ['count' => 2])` reads naturally; explicit $variables
     * win on a clash.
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
            if ($this->rendersKeysOnly() || $this->localMode || $this->offline) {
                return $key;
            }
            $profile = $this->i18nProfile($profile);
            $blob = $this->i18nLabels($profile);
            $strings = $blob['strings'] ?? [];
            $locale = $blob['locale'] ?? explode(':', $profile)[0];
            $value = null;
            foreach (I18n\Plurals::candidateKeys($key, $variables, $locale) as $candidate) {
                if (isset($strings[$candidate])) {
                    $value = $strings[$candidate];
                    break;
                }
            }
            $value ??= $fallback ?? $key;
            foreach ($variables as $name => $v) {
                $value = str_replace('{{' . $name . '}}', self::i18nVarString($v), $value);
            }
            return I18n\Plurals::format($value, $variables, $locale);
        } catch (\Throwable $e) {
            Logger::warn("t('$key'): rendered the key — " . $e->getMessage());
            return $key;
        }
    }

    /**
     * BCP 47 locale for a profile: the strings blob's `locale` when it was
     * fetched, else the profile's language (`ru` for `ru:prod`, when it is
     * shaped like a locale tag — a custom `marketing` profile is not), else `en`.
     */
    public function i18nLocale(?string $profile = null): string
    {
        $profile = $this->i18nProfile($profile);
        $blob = $this->i18nLabels($profile);
        $fromBlob = $blob['locale'] ?? null;
        if (is_string($fromBlob) && $fromBlob !== '') {
            return $fromBlob;
        }
        $head = explode(':', $profile)[0];
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $head) === 1 ? $head : 'en';
    }

    /**
     * Date / time / number / currency / list / relative-time formatters bound to
     * {@see i18nLocale()} for the profile. See {@see I18n\Formatter}.
     */
    public function i18nFormat(?string $profile = null): I18n\Formatter
    {
        return new I18n\Formatter($this->i18nLocale($profile));
    }

    /**
     * The profile's strings inlined as `<script id="i18n-data"
     * type="application/json">…</script>` so the browser has them on first
     * paint with no loader round-trip. `<`, `>`, `&` and U+2028/2029 are
     * \u-escaped, so a value holding `</script>` or `<!--` cannot break out of
     * the element. Empty string when the blob is unavailable.
     */
    public function i18nInlineData(?string $profile = null): string
    {
        $blob = $this->i18nLabels($this->i18nProfile($profile));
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
     * {@see i18nInlineData()} + {@see i18nScriptTag()} for one profile — both
     * halves carry the SAME profile. The loader re-fetches whatever its
     * data-profile names, so a loader left on the configured profile would
     * replace the inlined per-user language with the default one (sdk-ruby #740).
     *
     * $opts: ['clientKey' => string, 'baseUrl' => string, 'hideUntilReady' => bool].
     *
     * @param array<string, mixed> $opts
     */
    public function i18nHeadTags(?string $profile = null, array $opts = []): string
    {
        $profile = $this->i18nProfile($profile);
        $inline = $this->i18nInlineData($profile);
        $loader = $this->i18nScriptTag($opts['clientKey'] ?? null, $profile, $opts);
        return $inline === '' ? $loader : $inline . "\n" . $loader;
    }

    /**
     * GET the strings blob. Protected so a test can stand in for the network.
     *
     * @return array{locale?: string, strings: array<string, string>}|null
     */
    protected function fetchI18nStrings(string $profile, string $sdkKey): ?array
    {
        $url = self::cdnBase($this->cdnBaseUrl) . '/sdk/i18n/strings?profile=' . rawurlencode($profile);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-SDK-Key: ' . $sdkKey, 'Accept: application/json'],
            // Render-path fetch: a slow CDN must cost a page little, not hang it.
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("GET /sdk/i18n/strings: $err");
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status !== 200) {
            throw new \RuntimeException("GET /sdk/i18n/strings: HTTP $status");
        }
        $data = json_decode((string) $body, true);
        return is_array($data) ? self::normalizeI18nBlob($data) : null;
    }

    /**
     * Keep only what t() and the inline tag rely on: a string `locale` and a
     * flat string map.
     *
     * @param array<mixed> $data
     * @return array{locale?: string, strings: array<string, string>}
     */
    private static function normalizeI18nBlob(array $data): array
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
    private function storeI18n(string $cacheKey, ?array $blob, float $expires): void
    {
        // Bounded: profiles are few, but a caller deriving them from input mustn't grow this forever.
        if (count($this->i18nCache) >= 200 && !isset($this->i18nCache[$cacheKey])) {
            $this->i18nCache = [];
        }
        $this->i18nCache[$cacheKey] = ['blob' => $blob, 'expires' => $expires];
    }

    private function i18nProfile(?string $profile): string
    {
        return ($profile ?? '') !== '' ? (string) $profile : ($this->profile ?? 'en:prod');
    }

    private function rendersKeysOnly(): bool
    {
        return $this->renderKeysOnly ?? Env::isTestEnv();
    }

    /** `{{var}}` rendering of one variable value. */
    private static function i18nVarString(mixed $v): string
    {
        if (is_string($v)) return $v;
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_float($v)) return I18n\Plurals::fmtNum($v);
        if (is_scalar($v)) return (string) $v;
        if ($v instanceof \Stringable) return (string) $v;
        if ($v === null) return '';
        $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '';
    }

    /**
     * Return the devtools overlay <script> tag. se-devtools.js is a hosted,
     * self-executing bundle — nothing to install — that reads the project and
     * the PUBLIC client key off the tag. The overlay opens with Shift+Alt+S or
     * on any page loaded with `?se=1`.
     *
     * Every argument is OPTIONAL and falls back to what configure() set:
     * $projectId to the configured `projectId`, $opts['clientKey'] to
     * `clientKey`, $opts['baseUrl'] to `cdnBaseUrl`. $opts['defer'] (default
     * true) keeps the overlay off the critical rendering path — a developer tool
     * is never needed for first paint.
     *
     * $opts: ['clientKey' => string, 'baseUrl' => string, 'defer' => bool].
     */
    public function devtoolsScriptTag(?string $projectId = null, array $opts = []): string
    {
        $base = self::cdnBase($opts['baseUrl'] ?? $this->cdnBaseUrl);
        $pid = $projectId ?? $this->projectId ?? '';
        $key = $opts['clientKey'] ?? $this->clientKey ?? '';
        $this->warnMissingTagSetting('devtoolsScriptTag', 'projectId', $pid);
        $this->warnMissingTagSetting('devtoolsScriptTag', 'clientKey', $key);
        $attrs = [
            self::attr('data-project-id', $pid),
            self::attr('data-client-api-key', $key),
        ];
        if ($opts['defer'] ?? true) {
            $attrs[] = 'defer';
        }
        $src = htmlspecialchars($base . '/se-devtools.js', ENT_QUOTES);
        return '<script src="' . $src . '" ' . implode(' ', $attrs) . '></script>';
    }

    /**
     * Store the SSR tag defaults from a configure() options array, so the tag
     * helpers can be called with no arguments at all.
     *
     * @param array<string, mixed> $opts
     */
    private function applyTagOptions(array $opts): void
    {
        $this->clientKey = isset($opts['clientKey']) ? (string) $opts['clientKey'] : $this->clientKey;
        $this->profile = isset($opts['profile']) ? (string) $opts['profile'] : $this->profile;
        $this->projectId = isset($opts['projectId']) ? (string) $opts['projectId'] : $this->projectId;
        $this->cdnBaseUrl = isset($opts['cdnBaseUrl']) ? (string) $opts['cdnBaseUrl'] : $this->cdnBaseUrl;
        if (isset($opts['i18nCacheTtl']) && is_numeric($opts['i18nCacheTtl'])) {
            $this->i18nCacheTtl = max(0, (int) $opts['i18nCacheTtl']);
        }
        if (array_key_exists('renderKeysOnly', $opts)) {
            $this->renderKeysOnly = $opts['renderKeysOnly'] === null ? null : (bool) $opts['renderKeysOnly'];
        }
    }

    /**
     * A tag built with no key / project id is not an error — it renders, and the
     * browser bundle reports what it needs — but it is never what the caller
     * wanted. Logged once per (helper, setting): a tag helper runs on every
     * render, and one misconfiguration must not log a line per request.
     */
    private function warnMissingTagSetting(string $fnName, string $setting, string $value): void
    {
        if ($value !== '') {
            return;
        }
        $seen = "$fnName.$setting";
        if (isset($this->warnedTagSettings[$seen])) {
            return;
        }
        $this->warnedTagSettings[$seen] = true;
        Logger::warn("$fnName(): no $setting — pass it, or set '$setting' in configure() opts; the tag will render without it");
    }

    /**
     * Identity traits to publish on the bootstrap tag as `data-user`: the user's
     * attributes minus `anonymous_id` (which rides `data-anon-id`), dropping
     * null values only (empty strings and other present values are kept, to
     * match the cross-SDK contract). Insertion order is preserved for stable,
     * deterministic output. Returns null when nothing identified remains (a
     * purely anonymous request) so no PII is emitted on the tag.
     *
     * @param array<string, mixed> $identity
     */
    private static function identityAttrs(array $identity): ?string
    {
        if ($identity === []) {
            return null;
        }
        $traits = [];
        foreach ($identity as $key => $value) {
            if ($key === 'anonymous_id') {
                continue;
            }
            if ($value === null) {
                continue;
            }
            $traits[$key] = $value;
        }
        if ($traits === []) {
            return null;
        }
        return json_encode($traits, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function cdnBase(?string $override): string
    {
        return rtrim($override ?: self::DEFAULT_CDN_BASE, '/');
    }

    private static function attr(string $name, string $value): string
    {
        return $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
    }

    public function track(string $userId, string $eventName, array $properties = []): void
    {
        try {
            if ($this->localMode || $this->offline) return; // test/offline never sends events
            $safeProps = $this->stripPrivate($properties);
            $event = [
                'type' => 'metric',
                'event_name' => $eventName,
                'user_id' => $userId,
                'ts' => (int) (microtime(true) * 1000),
            ];
            if (!empty($safeProps)) $event['properties'] = $safeProps;
            $body = json_encode(['events' => [$event]], JSON_UNESCAPED_UNICODE);
            $this->postNonBlocking('/collect', $body);
        } catch (\Throwable $e) {
            // Fire-and-forget: a tracking failure must never break the caller.
            Logger::warn("track('$eventName'): event dropped — " . $e->getMessage());
        }
    }

    /**
     * Drop caller-marked private attributes from an outbound props bag. Returns
     * the props unchanged when no private attributes are configured.
     *
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    public function stripPrivate(array $props): array
    {
        if ($props === [] || $this->privateAttributes === []) return $props;
        foreach ($this->privateAttributes as $key) {
            unset($props[$key]);
        }
        return $props;
    }

    // ---- see() structured error reporting ----

    /**
     * Report a caught throwable (or a thrown non-throwable problem). Fire-and-
     * forget; never blocks or throws into the request path. Terminate with
     * ->to($outcome):
     *
     *     $client->see($e)->causesThe("checkout")->to("use cached prices");
     */
    public function see(mixed $problem): SeeChain
    {
        try {
            return new SeeChain($problem, $this->dispatchSee(...));
        } catch (\Throwable $e) {
            // Error reporting must never raise into the caller — hand back an
            // inert chain whose ->to() is a no-op.
            Logger::warn('see(): could not build report chain — ' . $e->getMessage());
            return new SeeChain($problem, static function (): void {
            });
        }
    }

    /**
     * Report a non-exception problem. The name is a stable fingerprint key —
     * put variable data in ->extras(), never the name.
     */
    public function seeViolation(string $name): SeeChain
    {
        try {
            return new SeeChain(new Violation($name), $this->dispatchSee(...));
        } catch (\Throwable $e) {
            Logger::warn('seeViolation(): could not build report chain — ' . $e->getMessage());
            return new SeeChain(new Violation($name), static function (): void {
            });
        }
    }

    /** Mark a throwable as expected control flow — reports nothing. */
    public function controlFlowException(\Throwable $err): ControlFlowChain
    {
        return new ControlFlowChain($err);
    }

    /**
     * Build the wire event and fire-and-forget POST it to /collect. No-op in
     * local/test mode. Spam-guarded. Never raises into caller code.
     *
     * @param array<string, mixed>|null $extras
     */
    private function dispatchSee(mixed $problem, string $subject, string $outcome, ?array $extras): void
    {
        if ($this->localMode || $this->offline) {
            return; // test/offline never sends events
        }
        try {
            $safeExtras = $extras !== null ? $this->stripPrivate($extras) : null;
            $ev = See::buildEvent(
                $problem,
                $subject,
                $outcome,
                $safeExtras,
                'server',
                self::VERSION,
                $this->env,
                SeeContext::correlationId()
            );
            if (!$this->seeLimiter->shouldSend($ev)) {
                return;
            }
            $body = json_encode(['events' => [$ev]], JSON_UNESCAPED_UNICODE);
            $this->postNonBlocking('/collect', $body);
        } catch (\Throwable $e) {
            // Reporting must never raise into caller code.
            Logger::warn('see(): report dropped — ' . $e->getMessage());
        }
    }

    /**
     * POST a single exposure for an enrolled ($user, $experiment, $group).
     * Deduped per process (bounded set) so repeated `assign()` calls in one
     * request/worker don't spam /collect. Fire-and-forget; no-op in local/test
     * mode. This is how {@see assignUniverse()} auto-logs — the browser's
     * auto-exposure parity for SSR.
     *
     * @param array<string, mixed> $user
     */
    private function postExposure(array $user, string $experiment, string $group): void
    {
        try {
            if ($this->localMode || $this->offline) return; // test/offline never sends events
            $uid = (string) ($user['user_id'] ?? $user['anonymous_id'] ?? '');
            $dedupKey = "$uid:$experiment:$group";
            if (isset($this->exposureSeen[$dedupKey])) return;
            if (count($this->exposureSeen) > 5000) $this->exposureSeen = [];
            $this->exposureSeen[$dedupKey] = true;
            $event = [
                'type' => 'exposure',
                'experiment' => $experiment,
                'group' => $group,
                'ts' => (int) (microtime(true) * 1000),
            ];
            if (isset($user['user_id']) && $user['user_id'] !== '') {
                $event['user_id'] = (string) $user['user_id'];
            }
            if (isset($user['anonymous_id']) && $user['anonymous_id'] !== '') {
                $event['anonymous_id'] = (string) $user['anonymous_id'];
            }
            $body = json_encode(['events' => [$event]], JSON_UNESCAPED_UNICODE);
            $this->postNonBlocking('/collect', $body);
        } catch (\Throwable $e) {
            // Fire-and-forget: an exposure failure must never break the caller.
            Logger::warn("postExposure('$experiment'): exposure dropped — " . $e->getMessage());
        }
    }

    private function fetchAll(): void
    {
        $newFlags = null;
        $newExps = null;
        $changed = false;

        [$flagsStatus, $flagsHeaders, $flagsBody] = $this->httpGet('/sdk/flags', $this->flagsEtag);
        if ($flagsStatus === 200) {
            if (!empty($flagsHeaders['etag'])) $this->flagsEtag = $flagsHeaders['etag'];
            $newFlags = json_decode($flagsBody, true);
            $changed = true;
        } elseif ($flagsStatus !== 304) {
            throw new \RuntimeException("/sdk/flags: $flagsStatus");
        }

        [$expsStatus, $expsHeaders, $expsBody] = $this->httpGet('/sdk/experiments', $this->expsEtag);
        if ($expsStatus === 200) {
            if (!empty($expsHeaders['etag'])) $this->expsEtag = $expsHeaders['etag'];
            $newExps = json_decode($expsBody, true);
            $changed = true;
        } elseif ($expsStatus !== 304) {
            throw new \RuntimeException("/sdk/experiments: $expsStatus");
        }

        if ($changed) {
            $this->applyData($newFlags, $newExps);
        }
    }

    /**
     * Install freshly-fetched blobs and notify change listeners. A null arg
     * means "that blob was not refreshed" (e.g. a 304) — keep the existing one.
     * Called from fetchAll() on any 200; tests drive change-listener firing
     * through this seam without real network.
     *
     * @internal Not part of the public contract — used by fetchAll() and tests.
     */
    public function applyData(?array $flags, ?array $exps): void
    {
        if ($flags !== null) $this->flagsBlob = $flags;
        if ($exps !== null) $this->expsBlob = $exps;
        $this->fireChange();
    }

    private function httpGet(string $path, ?string $etag): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = ['X-SDK-Key: ' . $this->apiKey];
        if ($etag !== null) $headers[] = 'If-None-Match: ' . $etag;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("GET $path: $err");
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headerStr = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        curl_close($ch);

        $parsed = [];
        foreach (preg_split('/\r?\n/', $headerStr) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $parsed[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status, $parsed, $body];
    }

    protected function postNonBlocking(string $path, string $body): void
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'X-SDK-Key: ' . $this->apiKey,
                'Content-Type: text/plain',
            ],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]);
        @curl_exec($ch);
        curl_close($ch);
    }
}

<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * The SDK core: owns the API key, base URLs, env, the network gate, logging,
 * telemetry, internal error reporting, identity (the attributes transform and
 * the anonymous id), the HTTP + `/collect` transport, the module registry and
 * the lifecycle (fetch / refresh / change listeners). It holds no feature
 * logic: every feature method delegates by name to the configured module
 * ({@see Modules}) and, when that module is not configured, warns once and
 * returns the same default as a client that has not fetched yet.
 *
 * Users never construct this — {@see configure()} + {@see Client} is the
 * documented surface. It stays public for advanced/back-compat use.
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
    public const VERSION = '0.31.0';

    private string $apiKey;
    private string $baseUrl;
    private string $env;
    /** SDK diagnostic log level (silent<error<warn<info<debug). Default 'warn'. */
    private string $logLevel;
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
     * (LD/Statsig `privateAttributes`). Stripped from every outbound /collect
     * payload (track properties, see() extras).
     *
     * @var array<int, string>
     */
    private array $privateAttributes = [];

    /** Optional sticky-bucketing store (used by the experiments module). */
    private ?StickyBucketStore $stickyStore = null;

    /** @var array<int, callable> change listeners, keyed by registration id */
    private array $changeListeners = [];
    private int $nextListenerId = 0;

    /**
     * configure() options the SSR tag helpers and modules read at use time:
     * `clientKey` (the PUBLIC client key — never the server key), `profile`,
     * `projectId`, `cdnBaseUrl`, `i18nCacheTtl`, `renderKeysOnly`.
     *
     * @var array<string, mixed>
     */
    private array $options = [];

    /** @var array<string, bool> missing-setting warnings already logged */
    private array $warnedTagSettings = [];

    /**
     * The configured modules, name => instance, in canonical order. Typed
     * loosely on purpose: core names no module class.
     *
     * @var array<string, object>
     */
    private array $modules = [];

    /** Shared rules data for flags + experiments ({@see Rules\Rules}); null until one asks. */
    private ?object $rules = null;

    /** @var array<string, string> last ETag per fetched path */
    private array $etags = [];

    /**
     * Default engine backing the package-level functions AND the user-bound
     * {@see Client}. Last constructed (or first {@see configure()}'d) wins.
     */
    private static ?Engine $default = null;

    /**
     * @param array<int, string> $privateAttributes Attribute names stripped from
     *        every outbound /collect payload (LD/Statsig private attributes).
     * @param StickyBucketStore|null $stickyStore Sticky-bucketing store for the
     *        experiments module; absent ⇒ deterministic.
     * @param string|null $logLevel 'silent'|'error'|'warn'|'info'|'debug'; null or
     *        unknown ⇒ 'warn'. Sets the process-wide {@see Logger} level.
     * @param bool $disableInternalErrorReporting Opt out of the internal
     *        self-monitoring channel ({@see InternalReport}).
     * @param bool|null $disableTelemetry null ⇒ on in production, off elsewhere.
     * @param bool|null $isNetworkEnabled Master switch for ALL outbound requests.
     *        null ⇒ on in production, off elsewhere ({@see Env::isProductionEnv()}).
     * @param array<int, string>|null $modules The modules to start — module class
     *        names (`Flags\FlagsModule::class`) or names (`'flags'`). null ⇒ every
     *        module. See {@see Modules}.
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
        ?bool $isNetworkEnabled = null,
        ?array $modules = null
    ) {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl ?? self::DEFAULT_BASE_URL, '/');
        $this->env = $env;
        $this->privateAttributes = array_values($privateAttributes);
        $this->stickyStore = $stickyStore;
        $this->logLevel = $logLevel ?? 'warn';
        Logger::setLevel($this->logLevel);
        // Environment-derived egress defaults: ON in production, OFF everywhere
        // else. An explicit $isNetworkEnabled / $disableTelemetry always wins.
        $prod = Env::isProductionEnv($env);
        $this->offline = !($isNetworkEnabled ?? $prod);
        $telemetryDisabled = $this->offline || ($disableTelemetry ?? !$prod);
        $this->telemetry = new Telemetry(
            $telemetryUrl ?? Telemetry::DEFAULT_TELEMETRY_URL,
            $apiKey,
            'server',
            $env,
            $telemetryDisabled
        );
        // Last constructed wins; configure() uses setDefaultIfAbsent() instead.
        self::setDefault($this);
        // Internal self-monitoring channel: ON by default, forced OFF in
        // local/test mode and whenever the master network gate is off.
        InternalReport::setContext('server', self::VERSION, !$disableInternalErrorReporting && !$this->offline);
        // Network gate off (but not test/snapshot mode): mark initialized so
        // reads answer from overrides / code defaults instead of
        // CLIENT_NOT_READY. init()/refresh() and every egress path are no-ops.
        if ($this->offline) {
            $this->initialized = true;
        }
        foreach (Modules::resolve($modules) as $name => $class) {
            $this->modules[$name] = new $class($this);
        }
    }

    // ---- default engine + configure --------------------------------------

    /** Register the engine backing the package-level functions and {@see Client}. */
    public static function setDefault(Engine $engine): void
    {
        self::$default = $engine;
    }

    /** Register $engine as the default ONLY if none is set yet (first wins). */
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
     * engine, store the optional $attributes transform used by every
     * {@see Client}, and fire the one-shot fetch for the configured modules.
     *
     * @param array<string, mixed> $opts Engine options: baseUrl, env,
     *        disableTelemetry, telemetryUrl, privateAttributes, stickyStore,
     *        logLevel, disableInternalErrorReporting, isNetworkEnabled,
     *        devOverrides, modules, plus the tag/i18n options.
     */
    public static function configure(string $apiKey, ?callable $attributes = null, array $opts = []): Engine
    {
        // First-config-wins: reuse the configured engine and only (re)set the
        // attributes transform when one was supplied.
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
            isset($opts['disableTelemetry']) ? (bool) $opts['disableTelemetry'] : null,
            $opts['telemetryUrl'] ?? null,
            $opts['privateAttributes'] ?? [],
            $opts['stickyStore'] ?? null,
            $opts['logLevel'] ?? null,
            (bool) ($opts['disableInternalErrorReporting'] ?? false),
            isset($opts['isNetworkEnabled']) ? (bool) $opts['isNetworkEnabled'] : null,
            self::modulesOption($opts),
        );
        $engine->applyTagOptions($opts);
        $engine->setDevOverrides((bool) ($opts['devOverrides'] ?? false));
        self::setDefaultIfAbsent($engine);
        self::$attributesTransform = $attributes;

        // One-shot fetch, fire-and-forget — never let a transient fetch failure
        // break configure().
        try {
            $engine->initOnce();
        } catch (\Throwable $e) {
            Logger::warn('configure(): initial fetch failed, reads return defaults until refresh — ' . $e->getMessage());
        }

        return $engine;
    }

    /**
     * The `modules` option as a list, or null (every module). A non-array value
     * is ignored with a warning — configure() never throws over it.
     *
     * @param array<string, mixed> $opts
     * @return array<int, mixed>|null
     */
    private static function modulesOption(array $opts): ?array
    {
        $m = $opts['modules'] ?? null;
        if ($m === null || is_array($m)) {
            return $m === null ? null : array_values($m);
        }
        if (is_string($m)) {
            return [$m];
        }
        Logger::warn("'modules' must be a list of module classes — ignored, starting every module");
        return null;
    }

    /**
     * REPLACE the process-wide engine + attributes transform. Unlike
     * {@see configure()} (first-config-wins), the configureFor* siblings replace
     * so a test suite can reconfigure between cases.
     *
     * @param array<string, mixed> $opts seeds: attributes, flags, configs, experiments.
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
     * Configure Shipeasy in **test mode** — no network, ever (no api key
     * needed). Seeds: `attributes` (transform), `flags` (`name => bool`),
     * `configs` (`name => value`), `experiments` (`name => [group, params]`).
     * `modules` narrows the started modules (default: every module). Replaces
     * any previously-configured engine.
     *
     * @param array<string, mixed> $opts
     */
    public static function configureForTesting(array $opts = []): self
    {
        return self::installGlobal(
            self::forTesting($opts['stickyStore'] ?? null, self::modulesOption($opts)),
            $opts
        );
    }

    /**
     * Configure Shipeasy **offline** — evaluate the REAL rules from an in-memory
     * `snapshot` or a JSON `path`, with no network. Optional `flags`/`configs`/
     * `experiments` overrides layer on top; `modules` narrows the started
     * modules. Replaces any previously-configured engine.
     *
     * @param array<string, mixed> $opts
     */
    public static function configureForOffline(array $opts = []): self
    {
        $modules = self::modulesOption($opts);
        if (isset($opts['path'])) {
            $engine = self::fromFile((string) $opts['path'], $opts['stickyStore'] ?? null, $modules);
        } elseif (isset($opts['snapshot']) && is_array($opts['snapshot'])) {
            $snap = $opts['snapshot'];
            $engine = self::fromSnapshot(
                is_array($snap['flags'] ?? null) ? $snap['flags'] : [],
                is_array($snap['experiments'] ?? null) ? $snap['experiments'] : [],
                $opts['stickyStore'] ?? null,
                $modules,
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

    /** @internal Reset global engine + transform + module warnings. Test-only seam. */
    public static function resetForTesting(): void
    {
        self::$default = null;
        self::$attributesTransform = null;
        Modules::resetWarnings();
    }

    /**
     * Build a no-network engine for tests: telemetry off, no API key, marked
     * initialized so it never fetches, track()/see() no-ops. Seed evaluations
     * with overrideFlag(), overrideConfig() and overrideExperiment().
     *
     * @param array<int, string>|null $modules null ⇒ every module
     */
    public static function forTesting(?StickyBucketStore $stickyStore = null, ?array $modules = null): self
    {
        $c = new self('', null, 'prod', true, null, [], $stickyStore, null, false, null, $modules);
        $c->localMode = true;
        $c->initialized = true;
        // Test mode never sends events — keep the internal channel inert too.
        InternalReport::setContext('server', self::VERSION, false);
        return $c;
    }

    /**
     * Build an offline engine backed by a JSON snapshot file holding
     * `{ "flags": <body of /sdk/flags>, "experiments": <body of /sdk/experiments> }`.
     *
     * @param array<int, string>|null $modules null ⇒ every module
     */
    public static function fromFile(string $path, ?StickyBucketStore $stickyStore = null, ?array $modules = null): self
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
        return self::fromSnapshot($flags, $experiments, $stickyStore, $modules);
    }

    /**
     * Build an offline engine from already-decoded blobs. No network, telemetry
     * off, marked initialized; evaluations run against the snapshot.
     *
     * @param array<int, string>|null $modules null ⇒ every module
     */
    public static function fromSnapshot(
        array $flags,
        array $experiments,
        ?StickyBucketStore $stickyStore = null,
        ?array $modules = null
    ): self {
        $c = new self('', null, 'prod', true, null, [], $stickyStore, null, false, null, $modules);
        $c->localMode = true;
        $c->initialized = true;
        $c->rulesIfConfigured()?->applyData($flags, $experiments);
        // Offline/test mode never sends events — keep the internal channel inert.
        InternalReport::setContext('server', self::VERSION, false);
        return $c;
    }

    // ---- module registry --------------------------------------------------

    /**
     * The configured module's instance, or null when it is not configured.
     *
     * @internal
     */
    public function module(string $name): ?object
    {
        return $this->modules[$name] ?? null;
    }

    /** True when $name (one of {@see Modules::NAMES}) is configured. */
    public function hasModule(string $name): bool
    {
        return isset($this->modules[$name]);
    }

    /**
     * The configured module names, in canonical order.
     *
     * @return array<int, string>
     */
    public function moduleNames(): array
    {
        return array_keys($this->modules);
    }

    /** The module's instance, or null after ONE warning per (module, $api). */
    private function need(string $name, string $api): ?object
    {
        $m = $this->modules[$name] ?? null;
        if ($m === null) {
            Modules::warnMissing($name, $api);
        }
        return $m;
    }

    /** The module's instance, or throw — for test helpers, which must fail loudly. */
    private function needForHelper(string $name, string $api): object
    {
        return $this->modules[$name] ?? throw Modules::missingForHelper($name, $api);
    }

    /**
     * The rules data shared by flags + experiments, created on first call.
     * Only those two modules call it — no other path loads the rules code.
     *
     * @internal
     */
    public function rules(): Rules\Rules
    {
        /** @var Rules\Rules */
        return $this->rules ??= new Rules\Rules($this);
    }

    /** The shared rules data when flags or experiments is configured, else null. */
    private function rulesIfConfigured(): ?Rules\Rules
    {
        return $this->hasModule(Modules::FLAGS) || $this->hasModule(Modules::EXPERIMENTS)
            ? $this->rules()
            : null;
    }

    // ---- core state the modules read (@internal) --------------------------

    /** @internal */
    public function apiKey(): string
    {
        return $this->apiKey;
    }

    /** @internal */
    public function env(): string
    {
        return $this->env;
    }

    /** @internal */
    public function telemetry(): Telemetry
    {
        return $this->telemetry;
    }

    /** @internal True once the blobs were fetched (or test/offline mode). */
    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    /** @internal True when nothing may leave the process (test/snapshot mode or network off). */
    public function isLocalOnly(): bool
    {
        return $this->localMode || $this->offline;
    }

    /** @internal */
    public function stickyStore(): ?StickyBucketStore
    {
        return $this->stickyStore;
    }

    /** @internal A configure() option the modules read at use time. */
    public function option(string $name): mixed
    {
        return $this->options[$name] ?? null;
    }

    // ---- lifecycle --------------------------------------------------------

    /**
     * PHP-FPM style: fetch once per request, no background timer. Fetches only
     * what the configured modules need ({@see fetchPaths()}).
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
     * The edge paths the configured modules need: `/sdk/flags` for flags or
     * experiments (targeting / holdout gates), `/sdk/experiments` for
     * experiments. Empty for errors / events / i18n / bug_reports alone.
     *
     * @internal
     * @return array<int, string>
     */
    public function fetchPaths(): array
    {
        $paths = [];
        if ($this->hasModule(Modules::FLAGS) || $this->hasModule(Modules::EXPERIMENTS)) {
            $paths[] = '/sdk/flags';
        }
        if ($this->hasModule(Modules::EXPERIMENTS)) {
            $paths[] = '/sdk/experiments';
        }
        return $paths;
    }

    /**
     * Register a callback fired whenever the engine refreshes with a NEW server
     * response (a 200, never a 304, never in localMode). Returns an unsubscribe
     * callable. Relevant to long-running runtimes that call refresh().
     */
    public function onChange(callable $fn): callable
    {
        $id = $this->nextListenerId++;
        $this->changeListeners[$id] = $fn;
        return function () use ($id): void {
            unset($this->changeListeners[$id]);
        };
    }

    /** Re-fetch and fire change listeners on new data. No-op in localMode. */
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

    private function fetchAll(): void
    {
        $fresh = [];
        foreach ($this->fetchPaths() as $path) {
            [$status, $headers, $body] = $this->httpGet($path, $this->etags[$path] ?? null);
            if ($status === 200) {
                if (!empty($headers['etag'])) $this->etags[$path] = $headers['etag'];
                $decoded = json_decode($body, true);
                $fresh[$path] = is_array($decoded) ? $decoded : null;
            } elseif ($status !== 304) {
                throw new \RuntimeException("$path: $status");
            }
        }
        if ($fresh !== []) {
            $this->applyData($fresh['/sdk/flags'] ?? null, $fresh['/sdk/experiments'] ?? null);
        }
    }

    /**
     * Install freshly-fetched blobs and notify change listeners. A null arg
     * means "that blob was not refreshed" — keep the existing one.
     *
     * @internal Used by fetchAll() and tests.
     */
    public function applyData(?array $flags, ?array $exps): void
    {
        $this->rulesIfConfigured()?->applyData($flags, $exps);
        $this->fireChange();
    }

    // ---- overrides (test helpers: throw when the module is missing) -------

    /** Force getFlag($name) to return $value. Throws without the flags module. */
    public function overrideFlag(string $name, bool $value): void
    {
        /** @var Flags\FlagsModule $m */
        $m = $this->needForHelper(Modules::FLAGS, 'overrideFlag');
        $m->overrideFlag($name, $value);
    }

    /** Force getConfig($name) to return $value. Throws without the flags module. */
    public function overrideConfig(string $name, mixed $value): void
    {
        /** @var Flags\FlagsModule $m */
        $m = $this->needForHelper(Modules::FLAGS, 'overrideConfig');
        $m->overrideConfig($name, $value);
    }

    /**
     * Force the experiment $name to assign $group + $params (surfaces through
     * `universe(...)->assign()`). Throws without the experiments module.
     */
    public function overrideExperiment(string $name, string $group, mixed $params): void
    {
        /** @var Experiments\ExperimentsModule $m */
        $m = $this->needForHelper(Modules::EXPERIMENTS, 'overrideExperiment');
        $m->overrideExperiment($name, $group, $params);
    }

    /** Drop every flag/config/experiment override in the configured modules. */
    public function clearOverrides(): void
    {
        foreach ([Modules::FLAGS, Modules::EXPERIMENTS] as $name) {
            $m = $this->module($name);
            if ($m !== null) {
                /** @var Flags\FlagsModule|Experiments\ExperimentsModule $m */
                $m->clearOverrides();
            }
        }
    }

    /**
     * The project's override verify key + key id from the last /sdk/flags
     * response, or null (overrides are then never trusted).
     *
     * @internal
     * @return array{0: string, 1: string}|null [encodedKey, keyId]
     */
    public function overrideKeyInfo(): ?array
    {
        return $this->rulesIfConfigured()?->overrideKeyInfo();
    }

    /** Opt in/out of the dev-only `se_ov_dev` cookie (`devOverrides` configure option). */
    public function setDevOverrides(bool $on): void
    {
        $this->devOverrides = $on;
        $this->devOverridesActive = null;
    }

    /**
     * True only when `devOverrides` is on AND the process is non-production.
     * When on in a production process it is ignored with ONE warning.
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

    // ---- flags module -----------------------------------------------------

    /** Evaluate a flag; $default when unevaluable. Needs the flags module. */
    public function getFlag(string $name, array $user, bool $default = false): bool
    {
        /** @var Flags\FlagsModule|null $m */
        $m = $this->need(Modules::FLAGS, 'getFlag');
        return $m === null ? $default : $m->getFlag($name, $user, $default);
    }

    /** Evaluate a flag and report why. Needs the flags module. */
    public function getFlagDetail(string $name, array $user): FlagDetail
    {
        /** @var Flags\FlagsModule|null $m */
        $m = $this->need(Modules::FLAGS, 'getFlagDetail');
        return $m === null ? new FlagDetail(false, FlagDetail::CLIENT_NOT_READY) : $m->getFlagDetail($name, $user);
    }

    /** Read a dynamic config; $default when absent. Needs the flags module. */
    public function getConfig(string $name, mixed $default = null): mixed
    {
        /** @var Flags\FlagsModule|null $m */
        $m = $this->need(Modules::FLAGS, 'getConfig');
        return $m === null ? $default : $m->getConfig($name, $default);
    }

    /** Read a kill switch (optionally a named switch). Needs the flags module. */
    public function getKillswitch(string $name, ?string $switchKey = null): bool
    {
        /** @var Flags\FlagsModule|null $m */
        $m = $this->need(Modules::FLAGS, 'getKillswitch');
        return $m === null ? false : $m->getKillswitch($name, $switchKey);
    }

    // ---- identity ---------------------------------------------------------

    /**
     * Default anonymous_id to the request's __se_anon_id (resolved by
     * Identity::ensure()) when the caller passed no explicit unit. A
     * caller-supplied user_id/anonymous_id always wins.
     */
    public static function withBoundAnonId(array $user): array
    {
        $hasUnit = (isset($user['user_id']) && $user['user_id'] !== '')
            || (isset($user['anonymous_id']) && $user['anonymous_id'] !== '');
        if (!$hasUnit && ($anon = Identity::current()) !== null) {
            $user['anonymous_id'] = $anon;
        }
        return $user;
    }

    // ---- experiments module -----------------------------------------------

    /**
     * Assign $user within $universeName — at most one experiment, a single
     * deduped exposure when enrolled. Never throws. Needs the experiments
     * module; without it, a not-enrolled assignment.
     *
     * @param array<string, mixed> $user
     */
    public function assignUniverse(string $universeName, array $user): Assignment
    {
        /** @var Experiments\ExperimentsModule|null $m */
        $m = $this->need(Modules::EXPERIMENTS, 'universe()->assign');
        return $m === null ? new Assignment(null, null, []) : $m->assignUniverse($universeName, $user);
    }

    /** `$engine->universe('checkout')->assign($user)` — see {@see assignUniverse()}. */
    public function universe(string $name): UniverseHandle
    {
        return new UniverseHandle($this, $name);
    }

    // ---- SSR bootstrap (flags + experiments fill their parts) -------------

    /**
     * Batch-evaluate every loaded gate, config and experiment for $user into a
     * bootstrap payload keyed like the browser SDK's window.__SE_BOOTSTRAP.
     * Each configured module fills its own part; the rest stays empty. No
     * telemetry.
     */
    public function evaluate(array $user): array
    {
        $user = self::withBoundAnonId($user);
        /** @var Flags\FlagsModule|null $flags */
        $flags = $this->module(Modules::FLAGS);
        /** @var Experiments\ExperimentsModule|null $exps */
        $exps = $this->module(Modules::EXPERIMENTS);
        $f = $flags?->evaluate($user) ?? ['flags' => [], 'configs' => []];
        $e = $exps?->evaluate($user) ?? ['experiments' => [], 'universes' => []];
        return [
            'flags' => (object) $f['flags'],
            'configs' => (object) $f['configs'],
            'experiments' => (object) $e['experiments'],
            'killswitches' => (object) [],
            'universes' => (object) $e['universes'],
        ];
    }

    /**
     * The cross-platform SSR bootstrap <script> tag for a request. No key is
     * embedded. '' (with one warning) when neither flags nor experiments is
     * configured — there is nothing to bootstrap.
     *
     * $opts: ['anonId' => string, 'i18nProfile' => 'en:prod', 'baseUrl' => '...'].
     */
    public function bootstrapScriptTag(array $user = [], array $opts = []): string
    {
        if (!$this->hasModule(Modules::FLAGS) && !$this->hasModule(Modules::EXPERIMENTS)) {
            Modules::warnMissing(Modules::FLAGS, 'bootstrapScriptTag');
            return '';
        }
        $payload = $this->evaluate($user);
        $base = self::cdnBase($opts['baseUrl'] ?? $this->option('cdnBaseUrl'));
        $profile = $opts['i18nProfile'] ?? $this->option('profile') ?? 'en:prod';
        $attrs = [
            'data-se-bootstrap',
            'data-se-boot',
            self::attr('data-flags', json_encode($payload['flags'])),
            self::attr('data-configs', json_encode($payload['configs'])),
            self::attr('data-experiments', json_encode($payload['experiments'])),
            self::attr('data-killswitches', json_encode($payload['killswitches'])),
            self::attr('data-i18n-profile', (string) $profile),
            self::attr('data-api-url', $base),
        ];
        if (!empty($opts['anonId'])) {
            $attrs[] = self::attr('data-anon-id', $opts['anonId']);
        }
        // Carry the server-identified user so the browser SDK adopts the same
        // identity on first paint. anonymous_id already rides data-anon-id.
        $dataUser = self::identityAttrs($user);
        if ($dataUser !== null) {
            $attrs[] = self::attr('data-user', $dataUser);
        }
        $src = htmlspecialchars($base . '/sdk/runtime.js', ENT_QUOTES);
        return '<script src="' . $src . '" ' . implode(' ', $attrs) . '></script>';
    }

    // ---- i18n module ------------------------------------------------------

    /** The i18n loader <script> tag. Needs the i18n module; '' without it. */
    public function i18nScriptTag(?string $clientKey = null, ?string $profile = null, array $opts = []): string
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 'i18nScriptTag');
        return $m === null ? '' : $m->scriptTag($clientKey, $profile, $opts);
    }

    /**
     * The profile's published strings blob, or null. Needs the i18n module.
     *
     * @return array{locale?: string, strings: array<string, string>}|null
     */
    public function i18nLabels(?string $profile = null): ?array
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 'i18nLabels');
        return $m?->labels($profile);
    }

    /**
     * Server-side translate. Needs the i18n module; without it, the key.
     *
     * @param string|array<string, mixed>|null $fallback
     * @param array<string, mixed> $variables
     */
    public function t(string $key, string|array|null $fallback = null, array $variables = [], ?string $profile = null): string
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 't');
        return $m === null ? $key : $m->t($key, $fallback, $variables, $profile);
    }

    /** BCP 47 locale for a profile. Needs the i18n module; without it, 'en'. */
    public function i18nLocale(?string $profile = null): string
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 'i18nLocale');
        return $m === null ? 'en' : $m->locale($profile);
    }

    /**
     * Formatters bound to {@see i18nLocale()}. Needs the i18n module; without
     * it, a formatter for 'en'.
     */
    public function i18nFormat(?string $profile = null): I18n\Formatter
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 'i18nFormat');
        return $m === null ? new I18n\Formatter('en') : $m->format($profile);
    }

    /** The profile's strings inlined as JSON. Needs the i18n module; '' without it. */
    public function i18nInlineData(?string $profile = null): string
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 'i18nInlineData');
        return $m === null ? '' : $m->inlineData($profile);
    }

    /** i18nInlineData() + i18nScriptTag() for one profile. Needs the i18n module. */
    public function i18nHeadTags(?string $profile = null, array $opts = []): string
    {
        /** @var I18n\I18nModule|null $m */
        $m = $this->need(Modules::I18N, 'i18nHeadTags');
        return $m === null ? '' : $m->headTags($profile, $opts);
    }

    /**
     * Fetch a profile's strings blob through the overridable transport seam.
     *
     * @internal Called by the i18n module.
     * @return array<string, mixed>|null
     */
    public function fetchI18nStringsFor(string $profile, string $sdkKey): ?array
    {
        return $this->fetchI18nStrings($profile, $sdkKey);
    }

    /**
     * GET the strings blob from the CDN. Protected so a test can stand in for
     * the network.
     *
     * @return array<string, mixed>|null
     */
    protected function fetchI18nStrings(string $profile, string $sdkKey): ?array
    {
        $url = self::cdnBase($this->option('cdnBaseUrl')) . '/sdk/i18n/strings?profile=' . rawurlencode($profile);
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
        return is_array($data) ? $data : null;
    }

    // ---- devtools tag (core: needs no module) -----------------------------

    /**
     * The devtools overlay <script> tag (hosted se-devtools.js). Every argument
     * falls back to configure(): $projectId → `projectId`, $opts['clientKey'] →
     * `clientKey`, $opts['baseUrl'] → `cdnBaseUrl`. $opts['defer'] defaults true.
     */
    public function devtoolsScriptTag(?string $projectId = null, array $opts = []): string
    {
        $base = self::cdnBase($opts['baseUrl'] ?? $this->option('cdnBaseUrl'));
        $pid = (string) ($projectId ?? $this->option('projectId') ?? '');
        $key = (string) ($opts['clientKey'] ?? $this->option('clientKey') ?? '');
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
     * Store the tag / i18n defaults from a configure() options array, so the
     * helpers can be called with no arguments at all.
     *
     * @param array<string, mixed> $opts
     */
    private function applyTagOptions(array $opts): void
    {
        foreach (['clientKey', 'profile', 'projectId', 'cdnBaseUrl'] as $k) {
            if (isset($opts[$k])) {
                $this->options[$k] = (string) $opts[$k];
            }
        }
        if (isset($opts['i18nCacheTtl']) && is_numeric($opts['i18nCacheTtl'])) {
            $this->options['i18nCacheTtl'] = max(0, (int) $opts['i18nCacheTtl']);
        }
        if (array_key_exists('renderKeysOnly', $opts)) {
            $this->options['renderKeysOnly'] = $opts['renderKeysOnly'] === null ? null : (bool) $opts['renderKeysOnly'];
        }
    }

    /**
     * A tag built with no key / project id still renders, but it is never what
     * the caller wanted. Logged once per (helper, setting).
     *
     * @internal Also used by the i18n module.
     */
    public function warnMissingTagSetting(string $fnName, string $setting, string $value): void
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
     * Identity traits for the bootstrap tag's `data-user`: the attributes minus
     * `anonymous_id`, dropping nulls; null when nothing identified remains.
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
            if ($key === 'anonymous_id' || $value === null) {
                continue;
            }
            $traits[$key] = $value;
        }
        if ($traits === []) {
            return null;
        }
        return json_encode($traits, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @internal The CDN origin for the loader scripts, without a trailing slash. */
    public static function cdnBase(?string $override): string
    {
        return rtrim($override ?: self::DEFAULT_CDN_BASE, '/');
    }

    /** @internal One escaped HTML attribute. */
    public static function attr(string $name, string $value): string
    {
        return $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
    }

    // ---- events module ----------------------------------------------------

    /** Record a metric event for $userId. Needs the events module. */
    public function track(string $userId, string $eventName, array $properties = []): void
    {
        /** @var Events\EventsModule|null $m */
        $m = $this->need(Modules::EVENTS, 'track');
        $m?->track($userId, $eventName, $properties);
    }

    /**
     * Drop caller-marked private attributes from an outbound props bag.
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

    // ---- errors module ----------------------------------------------------

    /**
     * Report a caught throwable (or a thrown non-throwable problem). Terminate
     * with ->to($outcome). Needs the errors module; without it, an inert chain.
     *
     *     $engine->see($e)->causesThe("checkout")->to("use cached prices");
     */
    public function see(mixed $problem): SeeChainInterface
    {
        /** @var Errors\ErrorsModule|null $m */
        $m = $this->need(Modules::ERRORS, 'see');
        return $m === null ? new NullSeeChain() : $m->see($problem);
    }

    /** Report a non-exception problem. Needs the errors module. */
    public function seeViolation(string $name): SeeChainInterface
    {
        /** @var Errors\ErrorsModule|null $m */
        $m = $this->need(Modules::ERRORS, 'seeViolation');
        return $m === null ? new NullSeeChain() : $m->seeViolation($name);
    }

    /**
     * Mark a throwable as expected control flow — reports nothing. It only
     * stamps the throwable, so it works (after one warning) without the errors
     * module too.
     */
    public function controlFlowException(\Throwable $err): ControlFlowChain
    {
        /** @var Errors\ErrorsModule|null $m */
        $m = $this->need(Modules::ERRORS, 'controlFlowException');
        return $m === null ? new ControlFlowChain($err) : $m->controlFlowException($err);
    }

    // ---- transport --------------------------------------------------------

    /**
     * POST one event to /collect, fire-and-forget. Callers check
     * {@see isLocalOnly()} first.
     *
     * @internal The shared /collect transport for the modules.
     * @param array<string, mixed> $event
     */
    public function collect(array $event): void
    {
        $body = json_encode(['events' => [$event]], JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw new \RuntimeException('could not encode event: ' . json_last_error_msg());
        }
        $this->postNonBlocking('/collect', $body);
    }

    /**
     * GET $path from the edge. Protected so a test can stand in for the network.
     *
     * @return array{0: int, 1: array<string, string>, 2: string} [status, headers, body]
     */
    protected function httpGet(string $path, ?string $etag): array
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

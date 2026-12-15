# CLAUDE.md — shipeasy/shipeasy (PHP)

Guidance for AI agents (and humans) working in this repository.

## What this is

`shipeasy/shipeasy` — the **server** SDK for [Shipeasy](https://shipeasy.ai):
feature flags, dynamic configs, kill switches, A/B experiments, metric tracking,
`see()` error reporting, and SSR/i18n helpers. Server-key only; never embed in a
browser. PSR-4 under `src/Shipeasy/` (+ namespaced functions in
`src/Shipeasy/functions.php`); tests under `tests/` (run with `phpunit`). PHP is
request-scoped: `configure()` fetches once per request — there is no background
poll (long-running runtimes like Swoole/RoadRunner refresh on a schedule).

## The documented public surface (this is a contract)

Users are taught exactly **two** things, and the docs must never drift from them:

1. **`Shipeasy\configure()`** — and its siblings `Shipeasy\configureForTesting()` /
   `Shipeasy\configureForOffline()` — for setup.
2. **`new Shipeasy\Client($user)`** — the cheap, user-bound handle for *all* reads
   (`getFlag` / `getFlagDetail` / `getConfig` / `getKillswitch` / `track`, plus
   universe assignment via `universe(name)->assign()`).

Plus the package-level functions that let users avoid the heavyweight object:
`Shipeasy\overrideFlag` / `overrideConfig` / `overrideExperiment` /
`clearOverrides`, `onChange`, `bootstrapScriptTag` / `i18nScriptTag` /
`devtoolsScriptTag`, the global-form `ShipeasyProvider` (OpenFeature), the
`see()` family, and the bug intake `createBug` / `createFeatureRequest`.

**The `Engine` class is an internal detail. Do NOT document it.** It stays public
for advanced/back-compat use, but no page, snippet, skill, or the README should
tell a user to construct or call an `Engine`. New user-facing capability should
get a `configure`-style or package-level affordance, then be documented through it.

## Modules (core + six)

The SDK is modular (0.31.0): `Shipeasy\configure()` takes a `modules` option
listing the modules to start; absent ⇒ every module (existing integrations are
unchanged). Composer autoloads lazily, so a module's classes load only when it is
configured.

- **Core** (`Shipeasy\` root): `Engine` (keys, env, network gate, transport,
  `/collect`, lifecycle, the module registry by name), `Client`, `Modules`,
  `Module`, logging, telemetry, `InternalReport`, `Identity`, `Env`, the see()
  wire event + limiter + ambient context (`See`, `SeeLimiter`, `SeeContext` —
  self-monitoring builds the same event), `NullSeeChain`, and the thin result
  types the not-ready defaults return (`FlagDetail`, `Assignment`, the universe
  handles). **No feature logic.**
- **Modules**, one namespace each: `Flags\FlagsModule`,
  `Experiments\ExperimentsModule` (+ `ExperimentResult`, `InMemoryStickyStore`),
  `Events\EventsModule`, `Errors\ErrorsModule` (+ `SeeChain`, `Violation`,
  `ControlFlowChain`/`Tail`, `ExpectedRegistry`), `I18n\I18nModule` (+
  `Formatter`, `Message`, `Plurals`), `BugReports\BugReportsModule` (wraps
  `Admin\AdminClient`'s public intake; guzzle loads on the first call).
- **Shared rules** (flags + experiments only): `Rules\Rules` (blobs, verify key,
  request overrides), `Eval_`, `Murmur3`, `RequestOverrides`, `OverrideCookie`.

Rules: core names module classes only in `Modules::CLASSES` (`::class` strings
don't autoload) and in `@var` docblocks — never `new`/`instanceof`/static calls
on them outside a path that runs only when that module is configured (the two
deliberate exceptions: a missing-i18n `i18nFormat()` returns an `en` `Formatter`,
and a missing-errors `controlFlowException()` still marks the throwable). A read into
a missing module warns once per (module, API) via `Modules::warnMissing()` and
returns the not-ready default; test helpers throw (`Modules::missingForHelper()`).
`Engine::fetchPaths()` fetches only what configured modules need. A new feature
API goes into its module and gets a delegating method on `Engine` (+ a package
function if it is package-level). `tests/ModuleIsolationTest.php` runs a fresh
PHP process per module and fails if another module's class was declared — extend
its class lists when you add a class to a module.

## HARD RULE: change the SDK → update the docs in the SAME change

`docs/` is the published, user-facing source of truth (rendered at
<https://shipeasy-ai.github.io/sdk-php/> and ingested by the Shipeasy CLI/MCP
`docs` tooling and the central docs portal). Any change to the SDK's **public API
or behaviour** updates the relevant `docs/pages/*.md`, the matching
`docs/snippets/**`, and `docs/skill/SKILL.md` in the same commit; new
page/snippet/placeholder → also `docs/manifest.json`. See
[`docs/CLAUDE.md`](docs/CLAUDE.md) for structure and conventions.

**`README.md` is generated — do not hand-edit it.** It is assembled from the docs
by `scripts/gen-readme.php`. After editing `docs/`, run:

```bash
composer gen-readme   # or: php scripts/gen-readme.php
```

CI (`.github/workflows/tests.yml`) re-runs it and fails if `README.md` drifts.

## Versioning & release

- Bump **both** `Engine::VERSION` (`src/Shipeasy/Engine.php`, sent on every
  `see()` event) and the `version` in `composer.json`, and add a `CHANGELOG.md`
  entry.
- Publishing is **push-to-`main`**: the publish workflow self-tags `v$VERSION` and
  Packagist serves it. A version-bumped push to `main` IS the release.

## Checks before you commit

- `composer install && vendor/bin/phpunit` (the suite is hermetic — no network).
  CI runs PHP 8.1–8.4 via `tests.yml`. Locally `php -l` every file you touch.
- New public behaviour ships with a test.
- Docs updated per the hard rule; `docs/manifest.json` stays valid JSON and every
  path it lists exists.
- `composer gen-readme` and commit the result (CI checks it's in sync).

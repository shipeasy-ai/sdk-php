# Modules — load only what you use

The SDK is one core plus six modules. List the modules you use in
`Shipeasy\configure()` and only those start: nothing else is fetched, and no
other module's code is loaded. Composer autoloads classes lazily, so an
errors-only app never loads the flag evaluator, the ICU formatter or the HTTP
client behind bug intake.

```php
require 'vendor/autoload.php';

use function Shipeasy\configure;
use Shipeasy\Errors\ErrorsModule;
use Shipeasy\Flags\FlagsModule;

configure($_ENV['SHIPEASY_SERVER_KEY'], null, [
    'modules' => [FlagsModule::class, ErrorsModule::class],   // the modules to start
]);
```

Reads are unchanged — `new Shipeasy\Client($user)` and the package-level
functions work exactly as before. It is still one package
(`composer require shipeasy/shipeasy`) and one `configure()` call.

## The six modules

| Module | Class | Covers | Fetches |
| --- | --- | --- | --- |
| flags | `Shipeasy\Flags\FlagsModule` | `getFlag`, `getFlagDetail`, `getConfig`, `getKillswitch`, `overrideFlag` / `overrideConfig` | `/sdk/flags` |
| experiments | `Shipeasy\Experiments\ExperimentsModule` | `universe($name)->assign()`, exposures, `overrideExperiment`, sticky bucketing | `/sdk/experiments` and `/sdk/flags` (targeting and holdout gates) |
| events | `Shipeasy\Events\EventsModule` | `track` | nothing |
| errors | `Shipeasy\Errors\ErrorsModule` | `see` / `seeViolation` / `controlFlowException` | nothing |
| i18n | `Shipeasy\I18n\I18nModule` | `t`, `i18nFormat`, `i18nLocale`, `i18nLabels`, `i18nInlineData`, `i18nScriptTag`, `i18nHeadTags` | the profile's strings, on first render |
| bug_reports | `Shipeasy\BugReports\BugReportsModule` | `createBug` / `createFeatureRequest` — public intake (client key) | nothing |

**Core** is the shared part every module builds on: configuration, the network
switch, logging, usage telemetry, the SDK's own error reporting, user identity
(the `attributes` transform, the anonymous id, `Identity::ensure()`), the
`/collect` transport, `Shipeasy\Client`, `onChange` / refresh, ambient see()
extras (`addExtras`), `withRequestOverrides` and `devtoolsScriptTag`. It holds no
feature logic.

`experiments` evaluates targeting and holdout gates with the same internal
evaluator as `flags`, so it fetches the flags blob too — but it never loads the
flags module, and `Client::getFlag()` still needs `FlagsModule`.
`bootstrapScriptTag()` renders whatever flags and experiments are configured and
returns `''` when neither is.

## The `modules` option

`modules` is the explicit list of modules to start. Entries are the module
classes (`FlagsModule::class` — naming a class does not load it) or their names
(`'flags'`, `'bug_reports'`). Only listed modules fetch and answer.

| `modules` | Started |
| --- | --- |
| not set (or `null`) | every module — the behaviour before modules existed |
| `[FlagsModule::class, …]` | exactly those |
| `[]` | none — core only |

An entry that names no module is dropped with a warning, never thrown.

### Calling a module you did not configure

Nothing throws. The call logs **one** warning per module and API, naming the
class to add to `modules`, and returns the same default as a client that has not
fetched yet:

| Call | Without its module |
| --- | --- |
| `getFlag($name, $default)` | `$default` |
| `getFlagDetail($name)` | `value` false, reason `CLIENT_NOT_READY` |
| `getConfig($name, $default)` | `$default` |
| `getKillswitch($name)` | `false` |
| `universe($name)->assign()` | a not-enrolled assignment (`get()` returns your fallback) |
| `track(...)` | nothing sent |
| `Shipeasy\see($e)` / `seeViolation($name)` | an inert chain (`Shipeasy\NullSeeChain`), nothing sent |
| `Shipeasy\controlFlowException($e)` | still marks the throwable (it never sends anything) |
| `Shipeasy\t($key, …)` | `$key` |
| `i18nScriptTag()` / `i18nHeadTags()` / `i18nInlineData()` | `''` |
| `i18nLabels()` / `i18nLocale()` / `i18nFormat()` | `null` / `'en'` / an `en` formatter |
| `bootstrapScriptTag()` | `''` (needs flags or experiments) |
| `createBug(...)` / `createFeatureRequest(...)` | `null` |

`see()` and `seeViolation()` are typed `Shipeasy\SeeChainInterface`: the errors
module returns a `Shipeasy\SeeChain`, a missing one a `NullSeeChain`.

The test helpers are the exception: `overrideFlag()` / `overrideConfig()`
without `FlagsModule`, and `overrideExperiment()` without `ExperimentsModule`,
throw `LogicException` — a silently ignored override would hide a broken test.

## Keep the all-in-one setup

Leave `modules` out and every module starts, so existing integrations keep
working without a change:

```php
configure($_ENV['SHIPEASY_SERVER_KEY']);   // every module
```

## Laravel

Set `modules` in `config/shipeasy.php` (default `null`, every module); the
provider passes it to `configure()`:

```php
// config/shipeasy.php
'modules' => [
    \Shipeasy\Flags\FlagsModule::class,
    \Shipeasy\Errors\ErrorsModule::class,
],
```

`@shipeasyT`, `@shipeasyI18n` and `@shipeasyI18nHead` need the i18n module;
`@shipeasyBootstrap` needs flags or experiments.

## Optional dependencies

- **`guzzlehttp/guzzle`** — used only by `bug_reports` (and the optional Admin API
  client). It is a composer `suggest`, not a dependency: run
  `composer require guzzlehttp/guzzle` if you file bugs. Starting the module does
  not load it; the first intake call does, and throws a clear `LogicException`
  when it is missing.
- **`ext-intl`** — used only by i18n formatting (`i18nFormat()` and the ICU
  `{n, number}` / `{d, date}` arguments in `t()`). Without it they render
  locale-neutral.
- **`open-feature/sdk`** — only for the OpenFeature provider, which needs
  `FlagsModule`. See [OpenFeature](openfeature.md).

## Bug and feature intake

`BugReportsModule` files onto your project's ops queue with the **client** key
(the `clientKey` option, scope `tickets:public_create`). It is a thin door to the
public intake in the [Admin API client](admin-api.md):

```php
// composer require guzzlehttp/guzzle
configure($_ENV['SHIPEASY_SERVER_KEY'], null, [
    'clientKey' => $_ENV['SHIPEASY_CLIENT_KEY'],
    'modules'   => [\Shipeasy\BugReports\BugReportsModule::class],
]);

Shipeasy\createBug([
    'title'              => 'Checkout 500s on Safari',   // required
    'steps_to_reproduce' => 'Open the cart, tap the price row',
    'priority'           => 'high',                      // optional
    'tags'               => ['ios', 'checkout'],         // optional — matched to existing tags
    'user'               => ['user_id' => 'u_1'],         // optional
]);
Shipeasy\createFeatureRequest(['title' => 'Dark mode', 'use_case' => 'Reading at night']);
```

When a report is for one of your customers only, name them with `scope`. Triage can
then limit the change to them, behind a feature flag Shipeasy creates:

```php
Shipeasy\createFeatureRequest([
    'title' => 'PO number on invoices',
    'scope' => ['attr' => 'org_id', 'value' => $org->id, 'label' => $org->name],
]);
```

Both return the created ticket (`id`, `number`) and throw on a transport or
validation failure, like the Admin client. Pass a second argument to use another
client key for one call.

## Tests

`configureForTesting()` and `configureForOffline()` start every module unless you
pass `modules`, so a test seeds whatever the code under test reads. Pass the same
list as production to catch a read whose module you forgot.

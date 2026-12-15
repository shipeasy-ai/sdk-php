<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * The module registry — what makes the SDK modular.
 *
 * Core (this namespace's infrastructure: {@see Engine}, {@see Client}, the
 * transport, identity, logging, telemetry) holds no feature logic. Each of the
 * six modules lives in its own namespace and is started only when it is listed
 * in the `modules` option of {@see configure()}:
 *
 * | name          | class                                     |
 * | ------------- | ----------------------------------------- |
 * | `errors`      | {@see Errors\ErrorsModule}                |
 * | `i18n`        | {@see I18n\I18nModule}                    |
 * | `experiments` | {@see Experiments\ExperimentsModule}      |
 * | `flags`       | {@see Flags\FlagsModule}                  |
 * | `bug_reports` | {@see BugReports\BugReportsModule}        |
 * | `events`      | {@see Events\EventsModule}                |
 *
 * No `modules` option means every module — the behaviour before modules
 * existed, so existing integrations are unchanged.
 *
 * A call into a module that is not configured never throws: it logs ONE
 * warning per (module, API) naming what to add, then returns the same default
 * as a client that has not fetched yet. Test helpers (overrideFlag, …) are the
 * exception — they throw, since a silently ignored override hides a broken
 * test.
 */
final class Modules
{
    public const ERRORS = 'errors';
    public const I18N = 'i18n';
    public const EXPERIMENTS = 'experiments';
    public const FLAGS = 'flags';
    public const BUG_REPORTS = 'bug_reports';
    public const EVENTS = 'events';

    /** Canonical names, in canonical order — shared with every other Shipeasy SDK. */
    public const NAMES = [
        self::ERRORS,
        self::I18N,
        self::EXPERIMENTS,
        self::FLAGS,
        self::BUG_REPORTS,
        self::EVENTS,
    ];

    /**
     * name => module class. `::class` is resolved at compile time and never
     * triggers the autoloader, so this map loads no module code.
     */
    public const CLASSES = [
        self::ERRORS => Errors\ErrorsModule::class,
        self::I18N => I18n\I18nModule::class,
        self::EXPERIMENTS => Experiments\ExperimentsModule::class,
        self::FLAGS => Flags\FlagsModule::class,
        self::BUG_REPORTS => BugReports\BugReportsModule::class,
        self::EVENTS => Events\EventsModule::class,
    ];

    /** @var array<string, bool> "module|api" pairs that already warned */
    private static array $warned = [];

    /**
     * Resolve a `modules` option to the modules to start, as name => class in
     * canonical order. null ⇒ every module. Entries are module class names
     * (`Shipeasy\Flags\FlagsModule::class`, or a subclass implementing
     * {@see Module}) or names (`'flags'`, `'bug_reports'` / `'bugReports'`).
     * An entry that names no module is dropped with a warning — never thrown.
     *
     * @param array<int, mixed>|null $list
     * @return array<string, class-string<Module>>
     */
    public static function resolve(?array $list): array
    {
        if ($list === null) {
            return self::CLASSES;
        }
        $picked = [];
        foreach ($list as $entry) {
            $resolved = self::classOf($entry);
            if ($resolved === null) {
                Logger::warn(
                    "'modules': " . self::describe($entry) . ' is not a Shipeasy module — ignored (known: '
                    . implode(', ', array_values(self::CLASSES)) . ')'
                );
                continue;
            }
            [$name, $class] = $resolved;
            $picked[$name] ??= $class;
        }
        $ordered = [];
        foreach (self::NAMES as $name) {
            if (isset($picked[$name])) {
                $ordered[$name] = $picked[$name];
            }
        }
        return $ordered;
    }

    /**
     * The [name, class] one `modules` entry names, or null.
     *
     * @return array{0: string, 1: class-string<Module>}|null
     */
    private static function classOf(mixed $entry): ?array
    {
        if (!is_string($entry) || $entry === '') {
            return null;
        }
        $class = ltrim($entry, '\\');
        $name = array_search($class, self::CLASSES, true);
        if (is_string($name)) {
            return [$name, self::CLASSES[$name]];
        }
        $short = strtolower(str_replace(['-', ' '], '_', $entry));
        if ($short === 'bugreports') {
            $short = self::BUG_REPORTS;
        }
        if (isset(self::CLASSES[$short])) {
            return [$short, self::CLASSES[$short]];
        }
        // A custom stand-in (tests): loading it is the caller's choice.
        if (str_contains($class, '\\') && class_exists($class) && is_subclass_of($class, Module::class)) {
            $name = $class::moduleName();
            return in_array($name, self::NAMES, true) ? [$name, $class] : null;
        }
        return null;
    }

    private static function describe(mixed $entry): string
    {
        if (is_string($entry)) {
            return "'$entry'";
        }
        return is_object($entry) ? get_class($entry) . ' instance' : get_debug_type($entry);
    }

    /**
     * Log ONE warning per (module, API) for a call into a module that is not
     * configured. $api names what the caller invoked.
     */
    public static function warnMissing(string $name, string $api): void
    {
        $key = "$name|$api";
        if (isset(self::$warned[$key])) {
            return;
        }
        self::$warned[$key] = true;
        $class = self::CLASSES[$name] ?? $name;
        Logger::warn(
            "$api needs the $name module, which is not configured — add \\$class::class to the "
            . "'modules' option of Shipeasy\\configure(). Returning the default."
        );
    }

    /** The exception a test helper throws when its module is not configured. */
    public static function missingForHelper(string $name, string $api): \LogicException
    {
        $class = self::CLASSES[$name] ?? $name;
        return new \LogicException(
            "[shipeasy] $api() needs the $name module, which is not configured — add \\$class::class "
            . "to the 'modules' option (an ignored override would hide a broken test)"
        );
    }

    /** @internal Forget which (module, API) pairs warned. Test seam. */
    public static function resetWarnings(): void
    {
        self::$warned = [];
    }
}

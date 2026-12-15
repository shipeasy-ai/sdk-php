<?php

declare(strict_types=1);

namespace Shipeasy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Isolation is tested, not assumed: in a FRESH PHP process per module (the
 * suite itself has loaded everything, so isolation can only be observed from
 * outside), configure with that one module, exercise it, call every OTHER
 * module's API through Client and the package functions too, then assert —
 * via get_declared_classes() — that no other module's classes were loaded
 * (composer autoloads lazily, so a class that was never touched is absent).
 */
final class ModuleIsolationTest extends TestCase
{
    /**
     * What each module loads. An entry ending in `\` is a namespace prefix;
     * anything else is an exact class name.
     */
    private const MODULE_CLASSES = [
        'flags' => ['Shipeasy\\Flags\\'],
        'experiments' => ['Shipeasy\\Experiments\\', 'Shipeasy\\ExperimentResult', 'Shipeasy\\InMemoryStickyStore'],
        'errors' => [
            'Shipeasy\\Errors\\', 'Shipeasy\\SeeChain', 'Shipeasy\\Violation',
            'Shipeasy\\ControlFlowChain', 'Shipeasy\\ControlFlowTail', 'Shipeasy\\ExpectedRegistry',
        ],
        'events' => ['Shipeasy\\Events\\'],
        'i18n' => ['Shipeasy\\I18n\\'],
        'bug_reports' => ['Shipeasy\\BugReports\\', 'Shipeasy\\Admin\\', 'GuzzleHttp\\'],
    ];

    /** Shared by flags + experiments only: the rules data and evaluator. */
    private const RULES_CLASSES = [
        'Shipeasy\\Rules\\', 'Shipeasy\\Eval_', 'Shipeasy\\Murmur3',
        'Shipeasy\\RequestOverrides', 'Shipeasy\\OverrideCookie',
    ];

    private const MODULE_CLASS = [
        'flags' => 'Shipeasy\\Flags\\FlagsModule',
        'experiments' => 'Shipeasy\\Experiments\\ExperimentsModule',
        'errors' => 'Shipeasy\\Errors\\ErrorsModule',
        'events' => 'Shipeasy\\Events\\EventsModule',
        'i18n' => 'Shipeasy\\I18n\\I18nModule',
        'bug_reports' => 'Shipeasy\\BugReports\\BugReportsModule',
    ];

    /** What exercises each module itself (it must load its own code). */
    private const EXERCISE = [
        'flags' => '$out["own"] = $client->getFlag("f", true);',
        'experiments' => '$out["own"] = $client->universe("checkout")->assign()->get("color", "blue");',
        'errors' => '$out["own"] = get_class(Shipeasy\\see(new RuntimeException("boom"))->causesThe("checkout")->to("retry"));',
        'events' => '$client->track("clicked", ["a" => 1]); $out["own"] = true;',
        'i18n' => '$out["own"] = Shipeasy\\t("checkout.cta", "Buy now");',
        'bug_reports' => '$out["own"] = class_exists("GuzzleHttp\\\\Client") ? get_class(Shipeasy\\Engine::getDefault()->module("bug_reports")->intake()) : "no-guzzle";',
    ];

    /**
     * Calls every module's API with only $mod configured. The calls into the
     * missing modules must answer their defaults without loading their code.
     */
    private const PROBE = <<<'PHP'
        $out["getFlag"] = $client->getFlag("x", true);
        $out["getFlagDetail"] = $client->getFlagDetail("x")->reason;
        $out["getConfig"] = $client->getConfig("c", "cfg");
        $out["getKillswitch"] = $client->getKillswitch("k");
        $a = $client->universe("checkout")->assign();
        $out["assign"] = [$a->enrolled(), $a->get("color", "blue")];
        $client->track("clicked");
        $out["see"] = get_class(Shipeasy\see(new RuntimeException("boom"))->causesThe("checkout")->to("retry"));
        $out["seeViolation"] = get_class(Shipeasy\seeViolation("bad_state")->to("skip"));
        Shipeasy\addExtras(["order_id" => 1]);
        $out["t"] = Shipeasy\t("checkout.cta", "Buy now");
        $out["i18nScriptTag"] = Shipeasy\i18nScriptTag();
        $out["i18nHeadTags"] = Shipeasy\i18nHeadTags();
        $out["bootstrapScriptTag"] = Shipeasy\bootstrapScriptTag(["user_id" => "u_1"]) !== "";
        $out["devtoolsScriptTag"] = Shipeasy\devtoolsScriptTag("p_1") !== "";
        $unsubscribe = Shipeasy\onChange(function () {});
        $out["onChange"] = is_callable($unsubscribe);
        Shipeasy\clearOverrides();
        PHP;

    /** @return array<string, array{0: string}> */
    public static function modules(): array
    {
        $out = [];
        foreach (array_keys(self::MODULE_CLASSES) as $m) {
            $out[$m] = [$m];
        }
        return $out;
    }

    /**
     * Run a script in a fresh PHP process after composer's autoloader; it
     * fills $out. Network is off so nothing leaves the subprocess.
     *
     * @return array{classes: array<int, string>, out: array<string, mixed>, log: string}
     */
    private function runIsolated(string $body): array
    {
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        $script = <<<PHP
            <?php
            declare(strict_types=1);
            \$log = tempnam(sys_get_temp_dir(), "se-iso-");
            ini_set("error_log", \$log);
            require $autoload;
            \$out = [];
            try {
                $body
            } catch (\\Throwable \$e) {
                \$out["raised"] = get_class(\$e) . ": " . \$e->getMessage();
            }
            echo json_encode([
                "classes" => array_values(array_filter(
                    array_merge(get_declared_classes(), get_declared_interfaces()),
                    fn (\$c) => str_starts_with(\$c, "Shipeasy\\\\") || str_starts_with(\$c, "GuzzleHttp\\\\"),
                )),
                "out" => \$out,
                "log" => (string) file_get_contents(\$log),
            ]);
            @unlink(\$log);
            PHP;
        $file = tempnam(sys_get_temp_dir(), 'se-iso-script-');
        file_put_contents($file, $script);
        try {
            $env = ['SHIPEASY_ENV' => 'test', 'APP_ENV' => 'testing', 'PATH' => (string) getenv('PATH')];
            $proc = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', $file],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env
            );
            $this->assertIsResource($proc);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
        } finally {
            @unlink($file);
        }
        $this->assertSame(0, $code, "subprocess failed: $stderr $stdout");
        $data = json_decode((string) $stdout, true);
        $this->assertIsArray($data, "bad subprocess output: $stdout $stderr");
        return $data;
    }

    private function configureBody(string $mod): string
    {
        $class = self::MODULE_CLASS[$mod];
        return <<<PHP
            Shipeasy\\configure("sdk_server_test", null, [
                "isNetworkEnabled" => false,
                "clientKey" => "sdk_client_test",
                "projectId" => "p_1",
                "modules" => [\\$class::class],
            ]);
            \$client = new Shipeasy\\Client(["user_id" => "u_1"]);
            PHP;
    }

    /** @param array<int, string> $patterns */
    private static function matching(array $classes, array $patterns): array
    {
        return array_values(array_filter($classes, function (string $c) use ($patterns): bool {
            foreach ($patterns as $p) {
                if (str_ends_with($p, '\\') ? str_starts_with($c, $p) : $c === $p) {
                    return true;
                }
            }
            return false;
        }));
    }

    #[DataProvider('modules')]
    public function testOneModuleLoadsNoOtherModulesCode(string $mod): void
    {
        $r = $this->runIsolated($this->configureBody($mod) . "\n" . self::EXERCISE[$mod] . "\n" . self::PROBE);
        $this->assertArrayNotHasKey('raised', $r['out'], (string) ($r['out']['raised'] ?? ''));
        $classes = $r['classes'];

        // Its own module class is loaded…
        $this->assertContains(self::MODULE_CLASS[$mod], $classes);
        // …and nothing of any other module.
        foreach (self::MODULE_CLASSES as $other => $patterns) {
            if ($other === $mod) {
                continue;
            }
            $this->assertSame([], self::matching($classes, $patterns), "$mod loaded $other's code");
        }
        // The shared rules code only with flags or experiments.
        $rules = self::matching($classes, self::RULES_CLASSES);
        if (in_array($mod, ['flags', 'experiments'], true)) {
            $this->assertContains('Shipeasy\\Rules\\Rules', $rules);
        } else {
            $this->assertSame([], $rules, "$mod loaded the rules evaluator");
        }

        // Every read answered; the missing modules answered their defaults.
        $out = $r['out'];
        if ($mod !== 'flags') {
            $this->assertTrue($out['getFlag']);
            $this->assertSame('CLIENT_NOT_READY', $out['getFlagDetail']);
            $this->assertSame('cfg', $out['getConfig']);
            $this->assertFalse($out['getKillswitch']);
            $this->assertStringContainsString('getFlag needs the flags module', $r['log']);
        }
        if ($mod !== 'experiments') {
            $this->assertSame([false, 'blue'], $out['assign']);
        }
        if ($mod !== 'errors') {
            $this->assertSame('Shipeasy\\NullSeeChain', $out['see']);
            $this->assertSame('Shipeasy\\NullSeeChain', $out['seeViolation']);
        }
        if ($mod !== 'i18n') {
            $this->assertSame('checkout.cta', $out['t']);
            $this->assertSame('', $out['i18nScriptTag']);
            $this->assertSame('', $out['i18nHeadTags']);
        }
        $this->assertSame(in_array($mod, ['flags', 'experiments'], true), $out['bootstrapScriptTag']);
        $this->assertTrue($out['devtoolsScriptTag']);
        $this->assertTrue($out['onChange']);
    }

    public function testCoreAloneLoadsNoModule(): void
    {
        $r = $this->runIsolated(<<<'PHP'
            Shipeasy\configure("sdk_server_test", null, ["isNetworkEnabled" => false, "modules" => []]);
            $client = new Shipeasy\Client(["user_id" => "u_1"]);
            PHP . "\n" . self::PROBE);
        $this->assertArrayNotHasKey('raised', $r['out']);
        foreach (self::MODULE_CLASSES as $mod => $patterns) {
            $this->assertSame([], self::matching($r['classes'], $patterns), "core loaded $mod");
        }
        $this->assertSame([], self::matching($r['classes'], self::RULES_CLASSES));
    }

    public function testNoModulesOptionLoadsEveryModule(): void
    {
        $r = $this->runIsolated(<<<'PHP'
            $e = Shipeasy\configure("sdk_server_test", null, ["isNetworkEnabled" => false]);
            $out["modules"] = $e->moduleNames();
            PHP);
        $this->assertSame(['errors', 'i18n', 'experiments', 'flags', 'bug_reports', 'events'], $r['out']['modules']);
        foreach (self::MODULE_CLASS as $class) {
            $this->assertContains($class, $r['classes']);
        }
        // Guzzle still waits for the first intake call.
        $this->assertSame([], self::matching($r['classes'], ['GuzzleHttp\\', 'Shipeasy\\Admin\\']));
    }
}

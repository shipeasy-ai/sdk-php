<?php

declare(strict_types=1);

namespace Shipeasy\Tests;

use PHPUnit\Framework\TestCase;
use Shipeasy\BugReports\BugReportsModule;
use Shipeasy\Client;
use Shipeasy\Engine;
use Shipeasy\Errors\ErrorsModule;
use Shipeasy\Events\EventsModule;
use Shipeasy\Experiments\ExperimentsModule;
use Shipeasy\FlagDetail;
use Shipeasy\Flags\FlagsModule;
use Shipeasy\I18n\I18nModule;
use Shipeasy\Logger;
use Shipeasy\Modules;
use Shipeasy\NullSeeChain;
use Shipeasy\SeeChain;

/**
 * The modular SDK (0.31.0): one configure call with a `modules` list, only
 * listed modules fetch and answer, a missing module warns once and returns its
 * default, test helpers throw, and no list means every module.
 */
final class ModulesTest extends TestCase
{
    private string $prevErrorLog = '';
    private ?string $logFile = null;

    protected function setUp(): void
    {
        Engine::resetForTesting();
        $this->logFile = tempnam(sys_get_temp_dir(), 'se-mod-');
        $this->prevErrorLog = (string) (ini_get('error_log') ?: '');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->prevErrorLog);
        if ($this->logFile !== null && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
        Logger::setLevel('warn');
        Engine::resetForTesting();
    }

    private function log(): string
    {
        return $this->logFile !== null && is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
    }

    /** A network-on engine recording every GET path and /collect POST. */
    private function engine(?array $modules, array $opts = []): RecordingEngine
    {
        $e = new RecordingEngine('srv_key', null, 'prod', true, null, [], null, 'warn', true, true, $modules);
        Engine::setDefault($e);
        if ($opts !== []) {
            (new \ReflectionMethod(Engine::class, 'applyTagOptions'))->invoke($e, $opts);
        }
        return $e;
    }

    // ---- default: every module ----

    public function testNoModulesListStartsEveryModule(): void
    {
        $e = $this->engine(null);
        $this->assertSame(Modules::NAMES, $e->moduleNames());
        $this->assertSame(['/sdk/flags', '/sdk/experiments'], $e->fetchPaths());

        $e->init();
        $this->assertSame(['/sdk/flags', '/sdk/experiments'], $e->gets);
    }

    public function testConfigureWithoutModulesIsTheFullBarrel(): void
    {
        $e = \Shipeasy\configure('srv_key', null, ['isNetworkEnabled' => false]);
        $this->assertSame(Modules::NAMES, $e->moduleNames());
    }

    public function testConfigureTakesTheModuleList(): void
    {
        $e = \Shipeasy\configure('srv_key', null, [
            'isNetworkEnabled' => false,
            'modules' => [ErrorsModule::class, FlagsModule::class],
        ]);
        // Canonical order, whatever order the list came in.
        $this->assertSame(['errors', 'flags'], $e->moduleNames());
        $this->assertInstanceOf(FlagsModule::class, $e->module('flags'));
        $this->assertNull($e->module('experiments'));
    }

    public function testModuleNamesAreAcceptedAndUnknownEntriesAreDroppedWithAWarning(): void
    {
        $e = $this->engine(['flags', 'bugReports', '\\' . EventsModule::class, 'nope', \stdClass::class, 'flags']);
        $this->assertSame(['flags', 'bug_reports', 'events'], $e->moduleNames());
        $this->assertStringContainsString("'nope' is not a Shipeasy module", $this->log());
        $this->assertStringContainsString("'stdClass' is not a Shipeasy module", $this->log());
    }

    public function testAnEmptyListStartsNothing(): void
    {
        $e = $this->engine([]);
        $this->assertSame([], $e->moduleNames());
        $this->assertSame([], $e->fetchPaths());
    }

    // ---- only configured modules fetch ----

    public function testErrorsOnlyMakesNoFetch(): void
    {
        $e = $this->engine([ErrorsModule::class]);
        $e->init();
        $e->refresh();
        $this->assertSame([], $e->gets);
        $this->assertTrue($e->isInitialized());
    }

    public function testFlagsOnlyFetchesFlagsButNotExperiments(): void
    {
        $e = $this->engine([FlagsModule::class]);
        $e->init();
        $this->assertSame(['/sdk/flags'], $e->gets);
    }

    public function testExperimentsFetchesBothBlobs(): void
    {
        $e = $this->engine([ExperimentsModule::class]);
        $e->init();
        $this->assertSame(['/sdk/flags', '/sdk/experiments'], $e->gets);
    }

    public function testEventsI18nAndBugReportsFetchNothingAtConfigure(): void
    {
        $e = $this->engine([EventsModule::class, I18nModule::class, BugReportsModule::class]);
        $e->init();
        $this->assertSame([], $e->gets);
    }

    public function testFlagsOnlyEvaluatesTheFetchedBlob(): void
    {
        $e = $this->engine([FlagsModule::class]);
        $e->responses['/sdk/flags'] = ['gates' => ['on' => ['enabled' => true, 'rolloutPct' => 10000, 'rules' => []]]];
        $e->init();
        $this->assertTrue((new Client(['user_id' => 'u1']))->getFlag('on'));
    }

    // ---- a missing module warns once and returns the default ----

    public function testMissingFlagsModuleReturnsDefaultsAndWarnsOncePerApi(): void
    {
        $this->engine([ErrorsModule::class]);
        $c = new Client(['user_id' => 'u1']);

        $this->assertSame(true, $c->getFlag('x', true));
        $this->assertSame(false, $c->getFlag('y'));
        $this->assertSame('cfg', $c->getConfig('c', 'cfg'));
        $this->assertFalse($c->getKillswitch('k'));
        $d = $c->getFlagDetail('x');
        $this->assertFalse($d->value);
        $this->assertSame(FlagDetail::CLIENT_NOT_READY, $d->reason);

        $log = $this->log();
        $this->assertSame(1, substr_count($log, 'getFlag needs the flags module'));
        $this->assertStringContainsString('Shipeasy\\Flags\\FlagsModule::class', $log);
        $this->assertSame(1, substr_count($log, 'getConfig needs the flags module'));
        $this->assertSame(1, substr_count($log, 'getKillswitch needs the flags module'));
    }

    public function testMissingExperimentsModuleReturnsANotEnrolledAssignment(): void
    {
        $this->engine([FlagsModule::class]);
        $a = (new Client(['user_id' => 'u1']))->universe('checkout')->assign();
        $this->assertFalse($a->enrolled());
        $this->assertSame('blue', $a->get('color', 'blue'));
        (new Client(['user_id' => 'u2']))->universe('checkout')->assign();
        $this->assertSame(1, substr_count($this->log(), 'needs the experiments module'));
    }

    public function testMissingEventsModuleSendsNothing(): void
    {
        $e = $this->engine([FlagsModule::class]);
        (new Client(['user_id' => 'u1']))->track('clicked', ['a' => 1]);
        (new Client(['user_id' => 'u1']))->track('clicked');
        $this->assertSame([], $e->posts);
        $this->assertSame(1, substr_count($this->log(), 'track needs the events module'));
    }

    public function testMissingErrorsModuleReturnsAnInertChainAndSendsNothing(): void
    {
        $e = $this->engine([FlagsModule::class]);
        $chain = \Shipeasy\see(new \RuntimeException('boom'))->causesThe('checkout')->extras(['a' => 1])->to('retry');
        $this->assertInstanceOf(NullSeeChain::class, $chain);
        $this->assertInstanceOf(NullSeeChain::class, \Shipeasy\seeViolation('bad_state'));
        $this->assertSame([], $e->posts);
        $this->assertStringContainsString('see needs the errors module', $this->log());
    }

    public function testErrorsModuleReportsThroughCollect(): void
    {
        $e = $this->engine([ErrorsModule::class]);
        $chain = \Shipeasy\see(new \RuntimeException('boom'))->causesThe('checkout')->to('retry');
        $this->assertInstanceOf(SeeChain::class, $chain);
        $this->assertCount(1, $e->posts);
        $this->assertSame('error', json_decode($e->posts[0], true)['events'][0]['type']);
    }

    public function testEventsModuleTracksThroughCollect(): void
    {
        $e = $this->engine([EventsModule::class]);
        (new Client(['user_id' => 'u1']))->track('clicked');
        $this->assertCount(1, $e->posts);
        $this->assertSame('clicked', json_decode($e->posts[0], true)['events'][0]['event_name']);
    }

    public function testMissingI18nModuleRendersKeysAndEmptyTags(): void
    {
        $this->engine([FlagsModule::class], ['clientKey' => 'sdk_client_x']);
        $this->assertSame('checkout.cta', \Shipeasy\t('checkout.cta', 'Buy now'));
        $this->assertSame('', \Shipeasy\i18nScriptTag());
        $this->assertSame('', \Shipeasy\i18nHeadTags());
        $this->assertSame('', \Shipeasy\i18nInlineData());
        $this->assertNull(\Shipeasy\i18nLabels());
        $this->assertSame('en', \Shipeasy\i18nLocale());
        $this->assertStringContainsString('t needs the i18n module', $this->log());
    }

    public function testBootstrapTagNeedsFlagsOrExperiments(): void
    {
        $this->engine([ErrorsModule::class]);
        $this->assertSame('', \Shipeasy\bootstrapScriptTag(['user_id' => 'u1']));
        $this->assertStringContainsString('bootstrapScriptTag needs the flags module', $this->log());

        Engine::resetForTesting();
        $this->engine([ExperimentsModule::class]);
        $tag = \Shipeasy\bootstrapScriptTag(['user_id' => 'u1']);
        $this->assertStringContainsString('data-flags="{}"', $tag);
    }

    public function testDevtoolsTagIsCoreAndNeedsNoModule(): void
    {
        $this->engine([], ['projectId' => 'p1', 'clientKey' => 'sdk_client_x']);
        $this->assertStringContainsString('data-project-id="p1"', \Shipeasy\devtoolsScriptTag());
    }

    public function testMissingBugReportsModuleReturnsNull(): void
    {
        $this->engine([FlagsModule::class]);
        $this->assertNull(\Shipeasy\createBug(['title' => 'x']));
        $this->assertNull(\Shipeasy\createFeatureRequest(['title' => 'x']));
        $this->assertStringContainsString('createBug needs the bug_reports module', $this->log());
    }

    public function testControlFlowExceptionStillMarksWithoutTheErrorsModule(): void
    {
        $this->engine([FlagsModule::class]);
        $e = new \RuntimeException('expected');
        \Shipeasy\controlFlowException($e)->because('not found is normal');
        $this->assertTrue(\Shipeasy\ExpectedRegistry::isExpected($e));
    }

    // ---- test helpers fail loudly ----

    public function testOverrideFlagThrowsWithoutTheFlagsModule(): void
    {
        Engine::configureForTesting(['modules' => [ErrorsModule::class]]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('overrideFlag() needs the flags module');
        \Shipeasy\overrideFlag('x', true);
    }

    public function testOverrideConfigThrowsWithoutTheFlagsModule(): void
    {
        Engine::configureForTesting(['modules' => [ExperimentsModule::class]]);
        $this->expectException(\LogicException::class);
        \Shipeasy\overrideConfig('x', 1);
    }

    public function testOverrideExperimentThrowsWithoutTheExperimentsModule(): void
    {
        Engine::configureForTesting(['modules' => [FlagsModule::class]]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('overrideExperiment() needs the experiments module');
        \Shipeasy\overrideExperiment('exp', 'treatment', []);
    }

    public function testSeedingAnUnconfiguredModuleThrows(): void
    {
        $this->expectException(\LogicException::class);
        Engine::configureForTesting(['modules' => [ErrorsModule::class], 'flags' => ['x' => true]]);
    }

    public function testClearOverridesNeverThrows(): void
    {
        Engine::configureForTesting(['modules' => [ErrorsModule::class]]);
        \Shipeasy\clearOverrides();
        $this->addToAssertionCount(1);
    }

    public function testConfigureForTestingDefaultsToEveryModule(): void
    {
        $e = Engine::configureForTesting(['flags' => ['x' => true], 'experiments' => ['e' => ['on', []]]]);
        $this->assertSame(Modules::NAMES, $e->moduleNames());
        $this->assertTrue((new Client(['user_id' => 'u']))->getFlag('x'));
    }

    public function testConfigureForOfflineHonoursTheModuleList(): void
    {
        $e = Engine::configureForOffline([
            'snapshot' => ['flags' => ['gates' => ['on' => ['enabled' => true, 'rolloutPct' => 10000, 'rules' => []]]]],
            'modules' => [FlagsModule::class],
        ]);
        $this->assertSame(['flags'], $e->moduleNames());
        $this->assertTrue((new Client(['user_id' => 'u']))->getFlag('on'));
    }

    // ---- bug reports ----

    public function testBugReportsIntakeCarriesTheClientKey(): void
    {
        if (!class_exists(\GuzzleHttp\Client::class)) {
            $this->markTestSkipped('guzzlehttp/guzzle not installed');
        }
        $e = $this->engine([BugReportsModule::class], ['clientKey' => 'sdk_client_abc']);
        /** @var BugReportsModule $m */
        $m = $e->module('bug_reports');
        $cfg = $m->intake()->configuration();
        $this->assertSame('sdk_client_abc', $cfg->getApiKey('X-SDK-Key'));
        $this->assertSame('sdk_client_other', $m->intake('sdk_client_other')->configuration()->getApiKey('X-SDK-Key'));
    }

    public function testCreateBugPostsThePublicIntakeWithTheClientKey(): void
    {
        if (!class_exists(\GuzzleHttp\Handler\MockHandler::class)) {
            $this->markTestSkipped('guzzlehttp/guzzle not installed');
        }
        $this->engine([StubBugReportsModule::class], ['clientKey' => 'sdk_client_abc']);
        StubBugReportsModule::$history = [];
        StubBugReportsModule::$handler = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(201, ['Content-Type' => 'application/json'], '{"id":"t_1","number":7}'),
            new \GuzzleHttp\Psr7\Response(201, ['Content-Type' => 'application/json'], '{"id":"t_2","number":8}'),
        ]);

        $bug = \Shipeasy\createBug(['title' => 'Checkout 500s', 'priority' => 'high', 'tags' => ['ios']]);
        $this->assertSame(7, $bug->getNumber());
        $feature = \Shipeasy\createFeatureRequest(['title' => 'Dark mode', 'use_case' => 'night', 'scope' => ['attr' => 'org_id', 'value' => 'acme']]);
        $this->assertSame('t_2', $feature->getId());

        $req = StubBugReportsModule::$history[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('sdk_client_abc', $req->getHeaderLine('X-SDK-Key'));
        $body = json_decode((string) $req->getBody(), true);
        $this->assertSame('Checkout 500s', $body['title']);
        $this->assertSame(['ios'], $body['tags']);
        $body = json_decode((string) StubBugReportsModule::$history[1]['request']->getBody(), true);
        $this->assertSame(['attr' => 'org_id', 'value' => 'acme'], $body['scope']);
    }
}

/** Engine recording GETs (served from $responses) and /collect POSTs. */
class RecordingEngine extends Engine
{
    /** @var array<int, string> */
    public array $gets = [];
    /** @var array<int, string> */
    public array $posts = [];
    /** @var array<string, array<string, mixed>> */
    public array $responses = [];

    protected function httpGet(string $path, ?string $etag): array
    {
        $this->gets[] = $path;
        return [200, ['etag' => '"v1"'], json_encode($this->responses[$path] ?? [])];
    }

    protected function postNonBlocking(string $path, string $body): void
    {
        $this->posts[] = $body;
    }
}

/** The bug_reports module with its intake HTTP served by Guzzle's MockHandler. */
class StubBugReportsModule extends BugReportsModule
{
    public static ?\GuzzleHttp\Handler\MockHandler $handler = null;
    /** @var array<int, array<string, mixed>> */
    public static array $history = [];

    protected function ops(?string $clientKey): \Shipeasy\Admin\Generated\Api\OpsApi
    {
        $stack = \GuzzleHttp\HandlerStack::create(self::$handler);
        $stack->push(\GuzzleHttp\Middleware::history(self::$history));
        $http = new \GuzzleHttp\Client(['handler' => $stack]);
        return new \Shipeasy\Admin\Generated\Api\OpsApi($http, $this->intake($clientKey)->configuration());
    }
}

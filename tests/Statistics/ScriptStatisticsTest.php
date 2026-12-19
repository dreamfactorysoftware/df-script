<?php

namespace DreamFactory\Core\Script\Tests\Statistics;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Script\Components\ScriptHandler;
use DreamFactory\Core\Script\Services\Script;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\ServiceRequest;
use Orchestra\Testbench\TestCase;

/**
 * Request statistics notes for scripts: one script note per execution by engine, and a cache-hit note when a
 * scripted service answers a GET from its response cache.
 */
class ScriptStatisticsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(StatContext::class)) {
            $this->markTestSkipped('df-core without request statistics');
        }
        if (!class_exists('ScriptEngineManager')) {
            class_alias(\DreamFactory\Core\Script\Facades\ScriptEngineManager::class, 'ScriptEngineManager');
        }
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_WEB);
    }

    protected function tearDown(): void
    {
        if (class_exists(StatContext::class)) {
            StatContext::reset();
        }
        parent::tearDown();
    }

    private function useEngines(?\Throwable $makeFails = null): FakeEngineManager
    {
        $manager = new FakeEngineManager($makeFails);
        $this->app->instance('df.script', $manager);
        \DreamFactory\Core\Script\Facades\ScriptEngineManager::clearResolvedInstance('df.script');

        return $manager;
    }

    public function testEachRunIsNotedByEngine(): void
    {
        $this->useEngines();
        $runner = new HandlerProbe();
        $data = [];
        $runner->handleScript('a', 'x', 'nodejs', [], $data);
        $runner->handleScript('b', 'x', 'nodejs', [], $data);
        $runner->handleScript('c', 'x', 'PHP', [], $data);

        $this->assertSame(['nodejs' => 2, 'php' => 1], StatContext::snapshot()['scripts']);
    }

    public function testRunThatFailsIsStillNoted(): void
    {
        $manager = $this->useEngines();
        $manager->engine->result = ['exception' => new \RuntimeException('script failed')];
        $runner = new HandlerProbe();
        $data = [];
        try {
            $runner->handleScript('a', 'x', 'python3', [], $data);
            $this->fail('expected the script exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('script failed', $e->getMessage());
        }

        $this->assertSame(['python3' => 1], StatContext::snapshot()['scripts']);
    }

    public function testEngineThatCannotBeStartedIsNotNoted(): void
    {
        $this->useEngines(new \RuntimeException('engine not available'));
        $runner = new HandlerProbe();
        $data = [];
        try {
            $runner->handleScript('a', 'x', 'nodejs', [], $data);
            $this->fail('expected the engine exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('engine not available', $e->getMessage());
        }

        $this->assertSame([], StatContext::snapshot()['scripts']);
    }

    private function makeService(bool $cacheEnabled): ScriptProbe
    {
        return new ScriptProbe([
            'id'     => 7,
            'name'   => 'calc',
            'type'   => 'nodejs',
            'config' => [
                'type'          => 'nodejs',
                'content'       => 'return 1;',
                'cache_enabled' => $cacheEnabled,
                'cache_ttl'     => 60,
            ],
        ]);
    }

    /** Runs one GET as the request's entry call and returns whether it was noted as a cache hit. */
    private function entryGet(ScriptProbe $svc): bool
    {
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_WEB);
        StatContext::expectEntry('calc');
        $token = StatContext::enter($svc, Verbs::GET);
        $response = $svc->get();
        StatContext::leave($token, $response->getStatusCode(), false);

        return StatContext::snapshot()['entry_cache'];
    }

    public function testResponseCacheHitIsNotedOnce(): void
    {
        $svc = $this->makeService(true);

        $this->assertFalse($this->entryGet($svc), 'first call runs the script');
        $this->assertSame(1, $svc->runs);
        $this->assertTrue($this->entryGet($svc), 'second call is answered from the response cache');
        $this->assertSame(1, $svc->runs);
    }

    public function testScriptContentCacheIsNotAResponseCacheHit(): void
    {
        $svc = $this->makeService(false);

        $this->assertFalse($this->entryGet($svc));
        $this->assertFalse($this->entryGet($svc), 'only the script content came from the cache');
        $this->assertSame(2, $svc->runs);
    }

    public function testCacheHitOfAnInnerCallIsNotTheEntrysCacheHit(): void
    {
        $svc = $this->makeService(true);
        $this->entryGet($svc);

        StatContext::reset();
        StatContext::setMode(StatContext::MODE_WEB);
        StatContext::expectEntry('other');
        $outer = StatContext::enter(new NamedService('other', 3), Verbs::GET);
        $inner = StatContext::enter($svc, Verbs::GET);
        StatContext::leave($inner, $svc->get()->getStatusCode(), false);
        StatContext::leave($outer, 200, false);

        $snap = StatContext::snapshot();
        $this->assertFalse($snap['entry_cache']);
        $this->assertCount(1, $snap['inner']);
        $this->assertStringEndsWith('|1', array_key_first($snap['inner']));
    }
}

class HandlerProbe
{
    use ScriptHandler;
}

class FakeEngine
{
    public $result = ['script_result' => ['ok' => true]];

    public function runScript($script, $identifier, array $config = [], array &$data = [], &$output = null)
    {
        return $this->result;
    }
}

class FakeEngineManager
{
    public FakeEngine $engine;

    public function __construct(private ?\Throwable $makeFails = null)
    {
        $this->engine = new FakeEngine();
    }

    public function makeEngine($type, array $config = [])
    {
        if ($this->makeFails) {
            throw $this->makeFails;
        }

        return $this->engine;
    }
}

class NamedService
{
    public function __construct(private string $name, private int $id)
    {
    }

    public function getName()
    {
        return $this->name;
    }

    public function getType()
    {
        return 'test';
    }

    public function getServiceId()
    {
        return $this->id;
    }
}

/** Script service whose script run is replaced by a counter, so the response-cache path can be exercised. */
class ScriptProbe extends Script
{
    public int $runs = 0;

    public function handleScript($identifier, $script, $type, $config, &$data, $log_output = true)
    {
        $this->runs++;

        return ['response' => ['content' => ['n' => $this->runs], 'status_code' => 200]];
    }

    public function get()
    {
        $this->request = new ServiceRequest();
        $this->request->setMethod(Verbs::GET);
        $this->action = Verbs::GET;
        $this->resourcePath = '';
        $this->resourceArray = [];

        return $this->processRequest();
    }
}

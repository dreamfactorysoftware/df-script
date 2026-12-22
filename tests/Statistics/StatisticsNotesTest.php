<?php

namespace DreamFactory\Core\Script\Tests\Statistics;

use DreamFactory\Core\Script\Components\StatisticsNotes;
use Orchestra\Testbench\TestCase;

/**
 * Scripts run the same whatever df-core's request statistics do: a missing class or method is skipped and a note that
 * throws is ignored.
 */
class StatisticsNotesTest extends TestCase
{
    private string $context;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->context = StatisticsNotes::$context;
        if (!class_exists('ScriptEngineManager')) {
            class_alias(\DreamFactory\Core\Script\Facades\ScriptEngineManager::class, 'ScriptEngineManager');
        }
        $this->app->instance('df.script', new NotesEngineManager());
        \DreamFactory\Core\Script\Facades\ScriptEngineManager::clearResolvedInstance('df.script');
        NotesThatThrow::$calls = 0;
    }

    protected function tearDown(): void
    {
        StatisticsNotes::$context = $this->context;
        parent::tearDown();
    }

    public function testScriptRunsWhenTheNoteThrows(): void
    {
        StatisticsNotes::$context = NotesThatThrow::class;
        $data = [];
        $result = (new NotesHandler())->handleScript('a', 'x', 'nodejs', [], $data);
        $this->assertSame(1, NotesThatThrow::$calls);
        $this->assertSame(['ok' => true], $result);
    }

    public function testScriptRunsWithoutTheStatisticsClassOrMethod(): void
    {
        foreach (['DreamFactory\\Core\\Statistics\\NoSuchClass', NotesWithoutMethods::class] as $context) {
            StatisticsNotes::$context = $context;
            $data = [];
            $this->assertSame(['ok' => true], (new NotesHandler())->handleScript('a', 'x', 'nodejs', [], $data));
        }
    }

    public function testCacheHitNoteThatThrowsIsIgnored(): void
    {
        StatisticsNotes::$context = NotesThatThrow::class;
        StatisticsNotes::note('cacheHit');
        StatisticsNotes::note('noSuchNote', 1, 2);
        $this->assertSame(1, NotesThatThrow::$calls);
    }
}

class NotesThatThrow
{
    public static int $calls = 0;

    public static function script(string $type): void
    {
        self::$calls++;
        throw new \Error('note failed');
    }

    public static function cacheHit(): void
    {
        self::$calls++;
        throw new \RuntimeException('note failed');
    }
}

class NotesWithoutMethods
{
}

class NotesHandler
{
    use \DreamFactory\Core\Script\Components\ScriptHandler;
}

class NotesEngineManager
{
    public function makeEngine($type, array $config = [])
    {
        return new class {
            public function runScript($script, $identifier, array $config = [], array &$data = [], &$output = null)
            {
                return ['script_result' => ['ok' => true]];
            }
        };
    }
}

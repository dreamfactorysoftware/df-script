<?php

namespace DreamFactory\Core\Script\Tests\Components;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Script\Components\DisabledEngines;
use DreamFactory\Core\Script\Components\ScriptEngineManager;
use DreamFactory\Core\Script\Engines\Php;
use DreamFactory\Core\Script\Models\EventScript;
use DreamFactory\Core\Script\Models\Python3Config;
use DreamFactory\Core\Utility\ScriptingSetting;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DF_SCRIPTING_DISABLE (df.scripting.disable) names the script engines that are turned off.
 */
class DisabledEnginesTest extends TestCase
{
    const ENGINES = ['nodejs', 'php', 'python', 'python3'];

    /** @var Container */
    protected $app;

    /** @var array Warnings written to the log */
    public $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('config', new Repository([]));
        $this->app->instance('df.script', new ScriptEngineManager($this->app));
        $test = $this;
        $this->app->instance('log', new class($test) {
            public function __construct(private $test)
            {
            }

            public function warning($message)
            {
                $this->test->warnings[] = $message;
            }

            public function __call($name, $arguments)
            {
            }
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    protected function setting($value)
    {
        $this->app['config']->set('df.scripting.disable', $value);
    }

    /**
     * @param mixed $setting
     *
     * @return string[] engines the setting turns off
     */
    protected function turnedOff($setting)
    {
        $disabled = DisabledEngines::parse($setting);

        return array_values(array_filter(self::ENGINES, fn($type) => DisabledEngines::covers($disabled, $type)));
    }

    public static function settings(): array
    {
        return [
            'not set'                => [null, []],
            'empty'                  => ['', []],
            'blank'                  => ['  ', []],
            'false from env'         => [false, []],
            'all'                    => ['all', self::ENGINES],
            'all upper case, padded' => [' ALL ', self::ENGINES],
            'all among others'       => ['php,all', self::ENGINES],
            'php'                    => ['php', ['php']],
            'nodejs'                 => ['nodejs', ['nodejs']],
            'padded and mixed case'  => [' PHP , nodejs ', ['nodejs', 'php']],
            'space separated'        => ['php nodejs', ['nodejs', 'php']],
            'other separators'       => ['php;nodejs|python3', self::ENGINES],
            'json style list'        => ['["php","nodejs"]', ['nodejs', 'php']],
            'python covers python3'  => ['python', ['python', 'python3']],
            'python3 covers python'  => ['Python3', ['python', 'python3']],
            'python2'                => ['python2', ['python']],
            'whole names only'       => ['nophp, node, php7, pythonx', []],
            'joined with hyphen'     => ['php-nodejs', ['nodejs', 'php']],
            'joined with underscore' => ['PHP_NodeJS', ['nodejs', 'php']],
            'all joined to a name'   => ['all-php', self::ENGINES],
            'python2 joined'         => ['python2_php', ['php', 'python']],
            'punctuation only'       => ['-, _ ;', []],
            'unrecognized ignored'   => ['php, nodej', ['php']],
            'true from env'          => [true, self::ENGINES],
            'true'                   => ['true', self::ENGINES],
            'one'                    => ['1', self::ENGINES],
            'yes'                    => ['Yes', self::ENGINES],
            'on, padded'             => [' ON ', self::ENGINES],
            'false'                  => ['false', []],
            'zero'                   => ['0', []],
            'no'                     => ['NO', []],
            'off, padded'            => [' off ', []],
            'true in a list'         => ['php, true', ['php']],
            'list holding true'      => [[true], self::ENGINES],
            'list of names'          => [['PHP', 'nodejs'], ['nodejs', 'php']],
        ];
    }

    #[DataProvider('settings')]
    public function testSettingTurnsOffTheNamedEngines($setting, array $expected): void
    {
        $this->assertSame($expected, $this->turnedOff($setting));
    }

    #[DataProvider('settings')]
    public function testEveryEngineOffMatchesTheSharedSetting($setting, array $expected): void
    {
        // other packages read the setting through df-core's ScriptingSetting
        $this->assertSame(
            in_array(DisabledEngines::ALL, DisabledEngines::parse($setting), true),
            ScriptingSetting::coversAll($setting)
        );
        $this->assertSame(DisabledEngines::names($setting), ScriptingSetting::names($setting));
    }

    public function testAllCoversEngineTypesAddedByOtherPackages(): void
    {
        $this->assertTrue(DisabledEngines::covers(DisabledEngines::parse('all'), 'lua'));
        $this->assertTrue(DisabledEngines::covers(DisabledEngines::parse('lua'), 'LUA'));
        $this->assertFalse(DisabledEngines::covers(DisabledEngines::parse('php'), 'lua'));
        $this->assertTrue(DisabledEngines::covers(DisabledEngines::parse('my-engine'), 'my-engine'));
        $this->assertTrue(DisabledEngines::covers(DisabledEngines::parse('php, My_Engine'), 'my_engine'));
    }

    public function testParseReturnsNames(): void
    {
        $this->assertSame(['all'], DisabledEngines::parse('1'));
        $this->assertSame(['all'], DisabledEngines::parse(true));
        $this->assertSame([], DisabledEngines::parse('off'));
        $this->assertSame(['php-nodejs', 'php', 'nodejs'], DisabledEngines::parse('PHP-NodeJS'));
        $this->assertSame(['python', 'python3'], DisabledEngines::parse('python, python3'));
    }

    public function testTypeIsMatchedWithoutRegardToCase(): void
    {
        $this->assertTrue(DisabledEngines::covers(DisabledEngines::parse('php'), ' PHP '));
        $this->assertFalse(DisabledEngines::covers(DisabledEngines::parse('php'), ''));
        $this->assertFalse(DisabledEngines::covers(DisabledEngines::parse('php'), null));
    }

    public function testUnrecognizedNames(): void
    {
        $this->assertSame(['nodej', 'true'], DisabledEngines::unrecognized('php, NodeJ, all, python2, true', self::ENGINES));
        $this->assertSame([], DisabledEngines::unrecognized(' PHP , nodejs ', self::ENGINES));
        $this->assertSame([], DisabledEngines::unrecognized(null, self::ENGINES));
        foreach ([true, false, 'true', '1', 'yes', 'on', 'false', '0', 'no', 'off'] as $switch) {
            $this->assertSame([], DisabledEngines::unrecognized($switch, self::ENGINES));
        }
        $this->assertSame([], DisabledEngines::unrecognized('php-nodejs, all_php', self::ENGINES));
        $this->assertSame(['foo', 'foo-bar'], DisabledEngines::unrecognized('php-foo, foo-bar', self::ENGINES));
        $this->assertSame([], DisabledEngines::unrecognized('my-engine', array_merge(self::ENGINES, ['My-Engine'])));
    }

    public function testCheckReadsTheSetting(): void
    {
        $this->setting(' PHP , nodejs ');

        DisabledEngines::check('python3');
        DisabledEngines::check(null);
        $this->assertFalse(DisabledEngines::isDisabled('python3'));
        $this->assertTrue(DisabledEngines::isDisabled('php'));
        $this->assertFalse(DisabledEngines::allDisabled());

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('Scripting with nodejs is disabled for this instance.');
        DisabledEngines::check('nodejs');
    }

    public function testCheckWithAllRefusesEvenWithoutType(): void
    {
        $this->setting('all');
        $this->assertTrue(DisabledEngines::allDisabled());

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('All scripting is disabled for this instance.');
        DisabledEngines::check(null);
    }

    public function testTrueFromEnvRefusesEveryEngine(): void
    {
        $this->setting(true);
        $this->assertTrue(DisabledEngines::allDisabled());
        $this->assertTrue(DisabledEngines::isDisabled('lua'));

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('All scripting is disabled for this instance.');
        DisabledEngines::check('php');
    }

    public function testNothingIsTurnedOffByDefault(): void
    {
        foreach (self::ENGINES as $type) {
            DisabledEngines::check($type);
            $this->assertFalse(DisabledEngines::isDisabled($type));
        }
        DisabledEngines::check(null);
        $this->assertFalse(DisabledEngines::allDisabled());
    }

    public function testEngineManagerRefusesTurnedOffEngines(): void
    {
        $this->setting('python');
        $manager = new ScriptEngineManager($this->app);

        $this->assertInstanceOf(Php::class, $manager->makeEngine('php'));

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('Scripting with python3 is disabled for this instance.');
        $manager->makeEngine('python3');
    }

    public function testScriptedServiceOfATurnedOffEngineCannotBeSaved(): void
    {
        $this->setting('python');

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('Scripting with python3 is disabled for this instance.');
        Python3Config::setConfig(null, ['content' => 'return 1']);
    }

    public function testActiveEventScriptOfATurnedOffEngineCannotBeSaved(): void
    {
        $this->setting('PHP');

        $this->assertTrue((new EventScript())->validate(['type' => 'nodejs', 'is_active' => true]));

        foreach ([true, 1, '1', 'true', 2] as $active) {
            try {
                (new EventScript())->validate(['type' => 'php', 'is_active' => $active]);
                $this->fail('Saved an active script of a turned off engine with is_active ' . var_export($active, true));
            } catch (ServiceUnavailableException $ex) {
                $this->assertSame('Scripting with php is disabled for this instance.', $ex->getMessage());
            }
        }
    }

    public function testInactiveEventScriptOfATurnedOffEngineCanBeSaved(): void
    {
        $this->setting('all');

        foreach ([false, 0, '0', null] as $inactive) {
            $this->assertTrue((new EventScript())->validate(['type' => 'php', 'is_active' => $inactive]));
        }
        $this->assertTrue((new EventScript())->validate(['type' => 'php']));
    }

    public function testUnrecognizedNamesAreLoggedOncePerSetting(): void
    {
        $this->setting('php, nodej, test-' . __LINE__);

        DisabledEngines::isDisabled('php');
        DisabledEngines::isDisabled('nodejs');

        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('nodej', $this->warnings[0]);
        $this->assertStringContainsString('python2', $this->warnings[0]);
    }
}

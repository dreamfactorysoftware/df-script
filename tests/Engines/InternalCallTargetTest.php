<?php

namespace DreamFactory\Core\Script\Tests\Engines;

use DreamFactory\Core\Script\Engines\NodeJs;
use DreamFactory\Core\Script\Engines\Python;
use DreamFactory\Core\Script\Engines\Python3;
use Orchestra\Testbench\TestCase;

/**
 * Node.js and Python scripts call DreamFactory back (platform.api with a relative path) on an address the server
 * decides: df.scripting.internal_base_url, else APP_URL, else 127.0.0.1 on the local web server's port. The Host
 * header of the request that ran the script is not used.
 */
class InternalCallTargetTest extends TestCase
{
    private array $savedServer = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'example.invalid';
        $_SERVER['SERVER_NAME'] = 'example.invalid';
        $_SERVER['SERVER_PORT'] = '8080';
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    private function event(): array
    {
        return ['request' => ['method' => 'GET', 'headers' => ['host' => 'example.invalid'], 'payload' => []]];
    }

    public function testConfiguredInternalBaseUrlComesFirst(): void
    {
        config(['df.scripting.internal_base_url' => 'http://web:8081/', 'app.url' => 'https://df.example.com']);

        $this->assertSame(['protocol' => 'http', 'host' => 'web:8081'], InternalCallTargetProbe::target());
    }

    public function testAppUrlIsUsedWhenNoInternalBaseUrlIsSet(): void
    {
        config(['df.scripting.internal_base_url' => null, 'app.url' => 'https://df.example.com']);
        $this->assertSame(['protocol' => 'https', 'host' => 'df.example.com'], InternalCallTargetProbe::target());

        config(['app.url' => 'http://localhost']);
        $this->assertSame(['protocol' => 'http', 'host' => 'localhost'], InternalCallTargetProbe::target());
    }

    public function testLoopbackOnTheServerPortWhenNothingIsConfigured(): void
    {
        config(['df.scripting.internal_base_url' => '', 'app.url' => null]);
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());

        $_SERVER['SERVER_PORT'] = '80';
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1'], InternalCallTargetProbe::target());

        unset($_SERVER['SERVER_PORT']);
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1'], InternalCallTargetProbe::target());

        config(['df.scripting.default_protocol' => 'https']);
        $_SERVER['SERVER_PORT'] = '8443';
        $this->assertSame(['protocol' => 'https', 'host' => '127.0.0.1:8443'], InternalCallTargetProbe::target());
    }

    public function testUnusableUrlsAreSkipped(): void
    {
        foreach (['not a url', 'ftp://files.example.com', '/relative', '   '] as $bad) {
            config(['df.scripting.internal_base_url' => $bad, 'app.url' => $bad]);
            $this->assertSame(
                ['protocol' => 'http', 'host' => '127.0.0.1:8080'],
                InternalCallTargetProbe::target(),
                $bad
            );
        }
    }

    public function testNodeJsWrapperUsesTheInternalTarget(): void
    {
        config(['df.scripting.internal_base_url' => 'http://127.0.0.1', 'app.url' => 'http://localhost']);
        $engine = new NodeJsTargetProbe(['command_path' => '/bin/true']);

        $script = $engine->enrobe('return 1;', $this->event());

        $this->assertStringContainsString('var _host = "127.0.0.1";', $script);
        $this->assertStringContainsString('var _protocol = "http";', $script);
        $this->assertStringNotContainsString('_event.request.headers.host', $script);
    }

    public function testPythonWrappersUseTheInternalTarget(): void
    {
        config(['df.scripting.internal_base_url' => null, 'app.url' => 'https://df.example.com:8443/']);
        foreach ([new PythonTargetProbe(['command_path' => '/bin/true']), new Python3TargetProbe(['command_path' => '/bin/true'])] as $engine) {
            $script = $engine->enrobe('return 1', $this->event());

            $this->assertStringContainsString('__host = "df.example.com:8443";', $script, get_class($engine));
            $this->assertStringContainsString('__protocol = "https";', $script, get_class($engine));
            $this->assertStringNotContainsString('_event.request.headers.host', $script, get_class($engine));
        }
    }
}

class InternalCallTargetProbe extends Python3
{
    public static function target()
    {
        return static::internalCallTarget();
    }
}

trait EnrobeTargetProbeTrait
{
    public function enrobe($script, array $data)
    {
        return $this->enrobeScript($script, $data, static::buildPlatformAccess('test'));
    }
}

class NodeJsTargetProbe extends NodeJs
{
    use EnrobeTargetProbeTrait;
}

class PythonTargetProbe extends Python
{
    use EnrobeTargetProbeTrait;
}

class Python3TargetProbe extends Python3
{
    use EnrobeTargetProbeTrait;
}

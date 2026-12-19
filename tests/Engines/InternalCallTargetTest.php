<?php

namespace DreamFactory\Core\Script\Tests\Engines;

use DreamFactory\Core\Script\Engines\NodeJs;
use DreamFactory\Core\Script\Engines\Python;
use DreamFactory\Core\Script\Engines\Python3;
use Orchestra\Testbench\TestCase;

/**
 * Node.js and Python scripts call DreamFactory back (platform.api with a relative path) on an address the server
 * decides: df.scripting.internal_base_url, else APP_URL, each while this server can connect to it, else 127.0.0.1 on
 * the local web server's port. The Host header of the request that ran the script is not used.
 */
class InternalCallTargetTest extends TestCase
{
    private array $savedServer = [];

    /** Connection tests run so far, as "host:port". */
    private array $probes = [];

    /** Whether the connection test succeeds. */
    private bool $reachable = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'example.invalid';
        $_SERVER['SERVER_NAME'] = 'example.invalid';
        $_SERVER['SERVER_PORT'] = '8080';
        unset($_SERVER['HTTPS']);
        $this->forgetProbes();
        InternalCallTargetProbe::$callbackConnector = function (string $host, int $port, float $timeout) {
            $this->probes[] = $host . ':' . $port;

            return $this->reachable;
        };
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        InternalCallTargetProbe::$callbackConnector = null;
        $this->forgetProbes();
        parent::tearDown();
    }

    private function forgetProbes(): void
    {
        InternalCallTargetProbe::forget();
        foreach (glob(storage_path('framework/script-callback-*')) ?: [] as $f) {
            @unlink($f);
        }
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
        config(['df.scripting.internal_base_url' => 'http://web:8081/', 'df.scripting.app_url' => 'https://df.example.com']);

        $this->assertSame(['protocol' => 'http', 'host' => 'web:8081'], InternalCallTargetProbe::target());
        $this->assertSame(['web:8081'], $this->probes);
    }

    public function testConfiguredAddressThatCannotBeReachedFallsBackToLoopback(): void
    {
        config(['df.scripting.internal_base_url' => 'http://web:8081', 'df.scripting.app_url' => 'https://df.example.com']);
        $this->reachable = false;
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());
        $this->assertSame(['web:8081'], $this->probes, 'straight to the loopback address, APP_URL is not tried');

        // the loopback address itself is used as it is
        config(['df.scripting.internal_base_url' => 'http://127.0.0.1:8080']);
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());
        $this->assertSame(['web:8081'], $this->probes);
    }

    public function testAppUrlIsUsedWhenNoInternalBaseUrlIsSet(): void
    {
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'https://df.example.com']);
        $this->assertSame(['protocol' => 'https', 'host' => 'df.example.com'], InternalCallTargetProbe::target());

        config(['df.scripting.app_url' => 'http://localhost']);
        $this->assertSame(['protocol' => 'http', 'host' => 'localhost'], InternalCallTargetProbe::target());
        $this->assertSame(['df.example.com:443', 'localhost:80'], $this->probes);
    }

    public function testAppUrlThatCannotBeReachedFallsBackToLoopback(): void
    {
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'https://df.example.com:8443']);
        $this->reachable = false;

        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());
        $this->assertSame(['df.example.com:8443'], $this->probes);
    }

    public function testFrameworkDefaultAppUrlIsNotUsed(): void
    {
        // APP_URL not set: app.url holds the framework default, the package's own app_url is null
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => null, 'app.url' => 'http://localhost']);

        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());
        $this->assertSame([], $this->probes);
    }

    public function testConnectionTestResultIsReusedForAFewMinutes(): void
    {
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'http://df.internal:81']);
        $this->reachable = false;
        InternalCallTargetProbe::target();
        InternalCallTargetProbe::target();
        $this->assertCount(1, $this->probes, 'reused in this process');

        InternalCallTargetProbe::forget();
        $this->reachable = true;
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());
        $this->assertCount(1, $this->probes, 'reused by other processes through the file');

        $files = glob(storage_path('framework/script-callback-*'));
        $this->assertCount(1, $files);
        touch($files[0], time() - InternalCallTargetProbe::CALLBACK_PROBE_TTL - 1);
        InternalCallTargetProbe::forget();
        $this->assertSame(['protocol' => 'http', 'host' => 'df.internal:81'], InternalCallTargetProbe::target());
        $this->assertCount(2, $this->probes, 'tested again once the result is old');
    }

    public function testATestThatCannotRunKeepsAppUrl(): void
    {
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'http://df.internal']);
        InternalCallTargetProbe::$callbackConnector = function () {
            throw new \RuntimeException('no sockets');
        };

        $this->assertSame(['protocol' => 'http', 'host' => 'df.internal'], InternalCallTargetProbe::target());
    }

    public function testRealConnectionTest(): void
    {
        InternalCallTargetProbe::$callbackConnector = null;
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $port = (int)substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'http://127.0.0.1:' . $port]);
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:' . $port], InternalCallTargetProbe::target());

        fclose($server);
        $this->forgetProbes();
        $start = microtime(true);
        $this->assertSame(['protocol' => 'http', 'host' => '127.0.0.1:8080'], InternalCallTargetProbe::target());
        $this->assertLessThan(InternalCallTargetProbe::CALLBACK_PROBE_TIMEOUT + 0.5, microtime(true) - $start);
    }

    public function testLoopbackOnTheServerPortWhenNothingIsConfigured(): void
    {
        config(['df.scripting.internal_base_url' => '', 'df.scripting.app_url' => null]);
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
            config(['df.scripting.internal_base_url' => $bad, 'df.scripting.app_url' => $bad]);
            $this->assertSame(
                ['protocol' => 'http', 'host' => '127.0.0.1:8080'],
                InternalCallTargetProbe::target(),
                $bad
            );
        }
    }

    public function testNodeJsWrapperUsesTheInternalTarget(): void
    {
        config(['df.scripting.internal_base_url' => 'http://127.0.0.1', 'df.scripting.app_url' => 'http://localhost']);
        $engine = new NodeJsTargetProbe(['command_path' => '/bin/true']);

        $script = $engine->enrobe('return 1;', $this->event());

        $this->assertStringContainsString('var _host = "127.0.0.1";', $script);
        $this->assertStringContainsString('var _protocol = "http";', $script);
        $this->assertStringNotContainsString('_event.request.headers.host', $script);
    }

    public function testWrappersCallBackOnLoopbackWhenAppUrlCannotBeReached(): void
    {
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'https://df.example.com']);
        $this->reachable = false;
        $node = (new NodeJsTargetProbe(['command_path' => '/bin/true']))->enrobe('return 1;', $this->event());
        $this->assertStringContainsString('var _host = "127.0.0.1:8080";', $node);
        $python = (new Python3TargetProbe(['command_path' => '/bin/true']))->enrobe('return 1', $this->event());
        $this->assertStringContainsString('__host = "127.0.0.1:8080";', $python);
    }

    public function testPythonWrappersUseTheInternalTarget(): void
    {
        config(['df.scripting.internal_base_url' => null, 'df.scripting.app_url' => 'https://df.example.com:8443/']);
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

    public static function forget(): void
    {
        static::$callbackProbes = [];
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

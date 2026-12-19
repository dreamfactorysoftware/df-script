<?php
namespace DreamFactory\Core\Script\Components;

use DreamFactory\Core\Contracts\HttpStatusCodeInterface;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\Session;
use ScriptEngineManager;
use Log;
use Illuminate\Support\Arr;

trait ScriptHandler
{
    /**
     * @param string  $identifier
     * @param string  $script
     * @param string  $type
     * @param array   $config
     * @param array   $data
     * @param boolean $log_output
     *
     * @return array|null
     * @throws
     * @throws \DreamFactory\Core\Script\Exceptions\ScriptException
     * @throws \DreamFactory\Core\Exceptions\InternalServerErrorException
     * @throws \DreamFactory\Core\Exceptions\RestException
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException
     */
    public function handleScript($identifier, $script, $type, $config, &$data, $log_output = true)
    {
        $script = Session::translateLookups($script, true);
        $config = Session::translateLookups($config, true);
        if (!is_array($config)) {
            $config = [];
        }

        $engine = ScriptEngineManager::makeEngine($type, $config);

        if (class_exists(StatContext::class)) {
            StatContext::script((string)$type);
        }

        $output = null;
        $result = $engine->runScript($script, $identifier, $config, $data, $output);

        if ($log_output && !empty($output)) {
            Log::info("Script '$identifier' output:" . PHP_EOL . $output . PHP_EOL);
        }

        //  Bail on errors...
        if (!is_array($result)) {
            $message = "Script '$identifier' did not return an array: " . print_r($result, true);
            throw new InternalServerErrorException($message);
        }

        if (!empty($ex = Arr::get($result, 'exception'))) {
            if ($ex instanceof \Exception) {
                throw $ex;
            } elseif (is_array($ex)) {
                $code = Arr::get($ex, 'code', null);
                $message = Arr::get($ex, 'message', 'Unknown scripting error.');
                $status = Arr::get($ex, 'status_code', HttpStatusCodeInterface::HTTP_INTERNAL_SERVER_ERROR);
                throw new RestException($status, $message, $code);
            }
            throw new InternalServerErrorException(strval($ex));
        }

        // check for directly returned results, otherwise check for "response"
        if (!empty($response = Arr::get($result, 'script_result'))) {
            if (isset($response, $response['error'])) {
                if (is_array($response['error'])) {
                    $msg = Arr::get($response, 'error.message');
                } else {
                    $msg = $response['error'];
                }
                throw new InternalServerErrorException($msg);
            }

            return $response;
        }

        return $result;
    }
}
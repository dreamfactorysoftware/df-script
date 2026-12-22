<?php

return [
    'scripting' => [
        // Script engines to turn off: 'all', or a comma-delimited list of nodejs, php, python and/or python3
        // (case-insensitive). 'python' and 'python3' each cover both Python engines, 'python2' only the 'python' one.
        // 'true', '1', 'yes' or 'on' as the whole value means 'all'; empty, unset, 'false', '0', 'no' or 'off'
        // leaves every engine available. Queue workers read it when they start, so restart them
        // (php artisan queue:restart) after a change.
        'disable'     => env('DF_SCRIPTING_DISABLE'),
        // path to the installed nodejs executable
        'nodejs_path' => env('DF_NODEJS_PATH'),
        // path to the installed python executable
        'python_path' => env('DF_PYTHON_PATH'),
        // path to the installed python3 executable
        'python3_path' => env('DF_PYTHON3_PATH'),
        // base URL Node.js and Python scripts use for platform.api calls back to DreamFactory, e.g. http://127.0.0.1;
        // when unset, APP_URL. Either is used while this server can connect to it, else 127.0.0.1 on the local web
        // server's port
        'internal_base_url' => env('DF_SCRIPTING_INTERNAL_BASE_URL'),
        // APP_URL as set in the environment (null when it is not set; app.url then holds the framework default)
        'app_url' => env('APP_URL'),
        // protocol for those calls when 127.0.0.1 is used
        'default_protocol' => env('DF_SCRIPTING_DEFAULT_PROTOCOL', 'http'), // http or https
    ],
];

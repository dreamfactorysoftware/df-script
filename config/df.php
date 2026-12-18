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
        // protocol to use for Node.js and Python when making internal calls back to DreamFactory
        'default_protocol' => env('DF_SCRIPTING_DEFAULT_PROTOCOL', 'http'), // http or https
    ],
];

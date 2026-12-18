<?php

namespace DreamFactory\Core\Script\Components;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use Illuminate\Support\Facades\Log;

/**
 * Reads the df.scripting.disable setting (DF_SCRIPTING_DISABLE) and tells whether a script engine type may be used.
 *
 * The setting is a list of names, separated by commas, spaces or other punctuation, compared without regard to case:
 *  - empty or not set, or one of "false", "0", "no", "off": every engine is available
 *  - "all": every engine is turned off, including engines added by other packages
 *  - one of "true", "1", "yes", "on" as the whole value: the same as "all"
 *  - "nodejs", "php": that engine
 *  - "python" or "python3": both Python engines, "python" and "python3"
 *  - "python2": only the "python" engine
 *  - the name of any other registered engine: that engine
 * Names joined with "-" or "_" (e.g. "php-nodejs") count both as a whole and as their parts.
 * Other names are ignored, and reported once in the log.
 */
class DisabledEngines
{
    /**
     * Name that turns off every engine.
     */
    const ALL = 'all';

    /**
     * Whole values that turn off every engine, as "all" does.
     */
    const ON_VALUES = ['true', '1', 'yes', 'on'];

    /**
     * Whole values that leave every engine available.
     */
    const OFF_VALUES = ['false', '0', 'no', 'off'];

    /**
     * Names that stand for more than one engine type, or for an engine type of another name.
     */
    const GROUPS = [
        'python'  => ['python', 'python3'],
        'python3' => ['python3', 'python'],
        'python2' => ['python'],
    ];

    /**
     * @var array Settings already reported for unrecognized names in this process
     */
    protected static $reported = [];

    /**
     * Splits a setting into lower case names, including the parts of names joined with "-" or "_".
     *
     * @param mixed $setting String, list of strings, or a boolean from env()
     *
     * @return string[]
     */
    public static function names($setting)
    {
        $names = [];
        foreach (static::tokens($setting) as $token) {
            array_push($names, $token, ...static::parts($token));
        }

        return array_values(array_unique($names));
    }

    /**
     * Splits a setting into lower case names as written.
     *
     * @param mixed $setting
     *
     * @return string[]
     */
    protected static function tokens($setting)
    {
        if (is_array($setting)) {
            $setting = implode(',', array_filter($setting, 'is_scalar'));
        } elseif (is_bool($setting)) {
            $setting = $setting ? static::ALL : '';
        } elseif (!is_scalar($setting)) {
            return [];
        }

        $setting = strtolower(trim((string)$setting));
        if (in_array($setting, static::ON_VALUES, true)) {
            return [static::ALL];
        }
        if (in_array($setting, static::OFF_VALUES, true)) {
            return [];
        }

        $tokens = preg_split('/[^a-z0-9_\-]+/', $setting, -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_filter($tokens, fn($token) => 1 === preg_match('/[a-z0-9]/', $token));

        return array_values(array_unique($tokens));
    }

    /**
     * Parts of a name joined with "-" or "_"; none for a single name.
     *
     * @param string $token
     *
     * @return string[]
     */
    protected static function parts($token)
    {
        $parts = preg_split('/[_\-]+/', $token, -1, PREG_SPLIT_NO_EMPTY);

        return ($parts === [$token]) ? [] : $parts;
    }

    /**
     * Engine types a setting turns off, lower case; holds "all" when every engine is off.
     *
     * @param mixed $setting
     *
     * @return string[]
     */
    public static function parse($setting)
    {
        $disabled = [];
        foreach (static::names($setting) as $name) {
            array_push($disabled, ...(static::GROUPS[$name] ?? [$name]));
        }

        return array_values(array_unique($disabled));
    }

    /**
     * @param string[] $disabled As returned by parse()
     * @param string   $type     Engine type, e.g. "php"
     *
     * @return bool
     */
    public static function covers(array $disabled, $type)
    {
        if (in_array(static::ALL, $disabled, true)) {
            return true;
        }

        $type = strtolower(trim((string)$type));

        return ('' !== $type) && in_array($type, $disabled, true);
    }

    /**
     * Names in a setting that do not turn anything off.
     *
     * @param mixed    $setting
     * @param string[] $known Registered engine types
     *
     * @return string[]
     */
    public static function unrecognized($setting, array $known)
    {
        $known = array_merge([static::ALL], array_keys(static::GROUPS), array_map('strtolower', $known));

        $unrecognized = [];
        foreach (static::tokens($setting) as $token) {
            if (in_array($token, $known, true)) {
                continue;
            }
            $parts = static::parts($token);
            $unknownParts = array_diff($parts, $known);
            // a joined name with a known part reports only its other parts
            array_push($unrecognized, ...(count($unknownParts) < count($parts) ? $unknownParts : [$token]));
        }

        return array_values(array_unique($unrecognized));
    }

    /**
     * Engine types turned off on this instance.
     *
     * @return string[]
     */
    public static function current()
    {
        $setting = config('df.scripting.disable');
        static::report($setting);

        return static::parse($setting);
    }

    /**
     * @param string|null $type Engine type, e.g. "php"
     *
     * @return bool
     */
    public static function isDisabled($type)
    {
        return static::covers(static::current(), $type);
    }

    /**
     * @return bool
     */
    public static function allDisabled()
    {
        return in_array(static::ALL, static::current(), true);
    }

    /**
     * @param string|null $type Engine type, e.g. "php"; with none given only "all" applies
     *
     * @throws ServiceUnavailableException
     */
    public static function check($type)
    {
        $disabled = static::current();
        if (in_array(static::ALL, $disabled, true)) {
            throw new ServiceUnavailableException("All scripting is disabled for this instance.");
        }
        if (static::covers($disabled, $type)) {
            throw new ServiceUnavailableException("Scripting with $type is disabled for this instance.");
        }
    }

    /**
     * Logs names the setting holds that turn nothing off, once per setting and process.
     *
     * @param mixed $setting
     */
    protected static function report($setting)
    {
        if (empty($setting) || !is_scalar($setting)) {
            return;
        }

        $key = (string)$setting;
        if (isset(static::$reported[$key])) {
            return;
        }
        static::$reported[$key] = true;

        try {
            $known = array_keys(app('df.script')->getScriptEngineTypes());
            if (!empty($names = static::unrecognized($setting, $known))) {
                Log::warning(
                    'DF_SCRIPTING_DISABLE: ignoring unrecognized name(s) ' . implode(', ', $names) .
                    '. Use "all" or engine names: ' . implode(', ', array_merge($known, ['python2'])) . '.'
                );
            }
        } catch (\Throwable $ex) {
            // reporting is informational only
        }
    }
}

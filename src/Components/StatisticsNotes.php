<?php

namespace DreamFactory\Core\Script\Components;

/**
 * Notes for df-core's request statistics (script runs, cache hits). A df-core without the statistics, or without the
 * note method, is skipped, and a note never throws: scripts run the same either way.
 */
class StatisticsNotes
{
    /** The class that takes the notes (replaceable in tests). */
    public static string $context = 'DreamFactory\\Core\\Statistics\\StatContext';

    public static function note(string $method, ...$args): void
    {
        try {
            $class = static::$context;
            if (class_exists($class) && method_exists($class, $method)) {
                $class::$method(...$args);
            }
        } catch (\Throwable $e) {
            // statistics never change the script's result
        }
    }
}

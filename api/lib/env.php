<?php
// Reads .env. SECRET CODE = not set yet

class Env
{
    private static $values = [];

    public static function load($path)
    {
        if (!file_exists($path)) {
            return;
        }

        foreach (file($path) as $line) {
            $line = trim($line);
            if ($line == '' || $line[0] == '#' || strpos($line, '=') === false) {
                continue;
            }
            list($key, $value) = explode('=', $line, 2);
            self::$values[trim($key)] = trim(trim($value), '"\'');
        }
    }

    public static function get($key, $default = null)
    {
        if (!isset(self::$values[$key]) || self::$values[$key] == 'SECRET CODE') {
            return $default;
        }
        return self::$values[$key];
    }

    public static function has($key)
    {
        return self::get($key, '') != '';
    }

    public static function bool($key, $default = false)
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes']);
    }

    public static function int($key, $default)
    {
        $value = self::get($key);
        return is_numeric($value) ? (int) $value : $default;
    }
}

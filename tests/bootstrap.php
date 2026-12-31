<?php

require __DIR__.'/../vendor/autoload.php';

$GLOBALS['sms_test_config'] = [];

if (!function_exists('config')) {
    /**
     * @param string|null $key
     * @param mixed       $default
     *
     * @return mixed
     */
    function config($key = null, $default = null)
    {
        if ($key === null) {
            return $GLOBALS['sms_test_config'];
        }

        $segments = explode('.', $key);
        $value = $GLOBALS['sms_test_config'];
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }
}

if (!function_exists('env')) {
    /**
     * @param string $key
     * @param mixed  $default
     *
     * @return mixed
     */
    function env($key, $default = null)
    {
        return $default;
    }
}

if (!function_exists('class_basename')) {
    /**
     * @param mixed $class
     *
     * @return string
     */
    function class_basename($class)
    {
        $class = is_object($class) ? get_class($class) : $class;

        return basename(str_replace('\\', '/', $class));
    }
}

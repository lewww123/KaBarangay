<?php

namespace App\Support;

use Illuminate\Http\Request;

final class ProfilingRequestCache
{
    public static function remember(string $key, callable $callback): mixed
    {
        $request = self::request();
        $store = $request->attributes->get('_profiling_request_cache', []);

        if (array_key_exists($key, $store)) {
            return $store[$key];
        }

        $value = $callback();
        $store[$key] = $value;
        $request->attributes->set('_profiling_request_cache', $store);

        return $value;
    }

    public static function forget(string $key): void
    {
        $request = self::request();
        $store = $request->attributes->get('_profiling_request_cache', []);
        unset($store[$key]);
        $request->attributes->set('_profiling_request_cache', $store);
    }

    private static function request(): Request
    {
        return app('request');
    }
}

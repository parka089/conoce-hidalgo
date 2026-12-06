<?php

namespace App;

class Cache
{
    public static function remember(string $key, int $ttl, callable $resolver): mixed
    {
        if (
            !function_exists('apcu_fetch')
            || !function_exists('apcu_store')
            || !function_exists('apcu_enabled')
            || !apcu_enabled()
        ) {
            return $resolver();
        }

        $cacheKey = 'conoce_hidalgo_' . $key;
        $cachedValue = apcu_fetch($cacheKey, $cacheHit);
        if ($cacheHit) {
            return $cachedValue;
        }

        $value = $resolver();
        if (!apcu_store($cacheKey, $value, $ttl)) {
            error_log('No fue posible guardar el valor en APCu: ' . $key);
        }

        return $value;
    }
}

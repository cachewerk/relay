<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Psr\SimpleCache;

use Psr\SimpleCache\CacheInterface;

if (\PHP_VERSION_ID < 80000) {
    require_once __DIR__ . '/Php74/RelayCache.php';
} else {
    class RelayCache implements CacheInterface
    {
        use Concerns\InteractsWithRelay;

        /**
         * {@inheritdoc}
         */
        public function get($key, $default = null): mixed
        {
            return $this->fetch($key, $default);
        }
    }
}

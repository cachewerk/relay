<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Psr\SimpleCache;

use Psr\SimpleCache\CacheInterface;

class RelayCache implements CacheInterface
{
    use Concerns\InteractsWithRelay;

    /**
     * {@inheritdoc}
     */
    public function get($key, $default = null)
    {
        return $this->fetch($key, $default);
    }
}

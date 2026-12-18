<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Psr\SimpleCache;

use DateTime;
use TypeError;
use Throwable;
use Traversable;
use DateInterval;

use Relay\Relay;

use Psr\SimpleCache\CacheInterface;

class RelayCache implements CacheInterface
{
    /**
     * The Relay instance.
     *
     * @var Relay
     */
    protected Relay $relay;

    /**
     * Whether `Relay::getWithMeta()` can tell a stored `false` from a missing key.
     *
     * @var bool
     */
    protected bool $withMeta;

    /**
     * Creates a new `RelayCache` instance.
     *
     * @param  Relay  $relay
     * @return void
     */
    public function __construct(Relay $relay)
    {
        $this->relay = $relay;
        $this->withMeta = \version_compare((string) \phpversion('relay'), '0.11.1', '>=');
    }

    /**
     * {@inheritdoc}
     */
    public function get($key, $default = null): mixed
    {
        try {
            if ($this->withMeta) {
                $result = $this->relay->getWithMeta($key);

                if (! is_array($result) || ! is_array($result[1]) || $result[1]['length'] === -1) {
                    return $default;
                }

                return $result[0];
            }

            $item = $this->relay->get($key);
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }

        return $item === false ? $default : $item;
    }

    /**
     * {@inheritdoc}
     */
    public function set($key, $value, $ttl = null): bool
    {
        if ($ttl instanceof DateInterval) {
            $ttl = (new DateTime)->add($ttl)->getTimeStamp() - time();
        }

        if (is_int($ttl) && $ttl <= 0) {
            return $this->delete($key);
        }

        try {
            return is_null($ttl)
                ? (bool) $this->relay->set($key, $value)
                : (bool) $this->relay->setex($key, $ttl, $value);
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function delete($key): bool
    {
        try {
            return $this->relay->del($key) !== false;
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function clear(): bool
    {
        try {
            return (bool) $this->relay->flushdb();
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getMultiple($keys, $default = null): iterable
    {
        if ($keys instanceof Traversable) {
            $keys = \iterator_to_array($keys, false);
        }

        if (! \is_array($keys)) {
            throw new InvalidArgumentException(
                \sprintf('Cache keys must be array or Traversable, "%s" given', \gettype($keys))
            );
        }

        if (! $keys) {
            return [];
        }

        try {
            $items = $this->relay->mget($keys);
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }

        if (! is_array($items)) {
            $items = array_fill(0, count($keys), false);
        }

        $values = [];

        foreach (array_values($keys) as $index => $key) {
            $values[$key] = $items[$index] === false ? $default : $items[$index];
        }

        return $values;
    }

    /**
     * {@inheritdoc}
     */
    public function setMultiple($values, $ttl = null): bool // @phpstan-ignore-line
    {
        if ($values instanceof Traversable) {
            $values = \iterator_to_array($values, true);
        }

        if (! \is_array($values)) {
            throw new InvalidArgumentException(
                \sprintf('Cache keys must be array or Traversable, "%s" given', \gettype($values))
            );
        }

        if (! $values) {
            return true;
        }

        if ($ttl instanceof DateInterval) {
            $ttl = (new DateTime)->add($ttl)->getTimeStamp() - time();
        }

        if (is_int($ttl) && $ttl <= 0) {
            return $this->deleteMultiple(array_keys($values));
        }

        try {
            if (is_null($ttl)) {
                return (bool) $this->relay->mset($values);
            }

            foreach ($values as $key => $value) {
                $this->relay->setex((string) $key, $ttl, $value);
            }

            return true;
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteMultiple($keys): bool
    {
        if ($keys instanceof Traversable) {
            $keys = \iterator_to_array($keys, false);
        }

        if (! \is_array($keys)) {
            throw new InvalidArgumentException(
                \sprintf('Cache keys must be array or Traversable, "%s" given', \gettype($keys))
            );
        }

        if (! $keys) {
            return true;
        }

        try {
            return $this->relay->del(...$keys) !== false;
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function has($key): bool
    {
        try {
            return (bool) $this->relay->exists($key);
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }
}

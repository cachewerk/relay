<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Psr\SimpleCache;

use DateTime;
use TypeError;
use Throwable;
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
     * Creates a new `RelayCache` instance.
     *
     * @param  Relay  $relay
     * @return void
     */
    public function __construct(Relay $relay)
    {
        $this->relay = $relay;
    }

    /**
     * {@inheritdoc}
     */
    public function get($key, $default = null): mixed
    {
        $key = $this->validateKey($key);

        try {
            $result = $this->relay->getWithMeta($key);
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }

        if (! is_array($result) || ! is_array($result[1]) || $result[1]['length'] === -1) {
            return $default;
        }

        return $result[0];
    }

    /**
     * {@inheritdoc}
     */
    public function set($key, $value, $ttl = null): bool
    {
        $key = $this->validateKey($key);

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
        $key = $this->validateKey($key);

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
        if (! \is_iterable($keys)) {
            throw new InvalidArgumentException(
                \sprintf('Cache keys must be array or Traversable, "%s" given', \gettype($keys))
            );
        }

        $keys = $this->validateKeys($keys);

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

        foreach ($keys as $index => $key) {
            $values[$key] = $items[$index] === false ? $default : $items[$index];
        }

        return $values;
    }

    /**
     * {@inheritdoc}
     */
    public function setMultiple($values, $ttl = null): bool // @phpstan-ignore-line
    {
        if (! \is_iterable($values)) {
            throw new InvalidArgumentException(
                \sprintf('Cache keys must be array or Traversable, "%s" given', \gettype($values))
            );
        }

        $items = [];

        foreach ($values as $key => $value) {
            $items[\is_int($key) ? (string) $key : $this->validateKey($key)] = $value;
        }

        $values = $items;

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
        if (! \is_iterable($keys)) {
            throw new InvalidArgumentException(
                \sprintf('Cache keys must be array or Traversable, "%s" given', \gettype($keys))
            );
        }

        $keys = $this->validateKeys($keys);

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
        $key = $this->validateKey($key);

        try {
            return (bool) $this->relay->exists($key);
        } catch (TypeError $error) {
            throw new InvalidArgumentException($error->getMessage(), $error->getCode(), $error);
        } catch (Throwable $th) {
            throw new CacheException($th->getMessage(), $th->getCode(), $th);
        }
    }

    /**
     * Returns the key if it is a non-empty string.
     *
     * @param  mixed  $key
     * @return string
     *
     * @throws InvalidArgumentException
     */
    protected function validateKey($key): string
    {
        if (! \is_string($key) || $key === '') {
            throw new InvalidArgumentException(
                \sprintf('Cache key must be a non-empty string, %s given', \is_string($key) ? 'empty string' : \gettype($key))
            );
        }

        return $key;
    }

    /**
     * Returns the keys as strings, accepting integers since PHP casts numeric array keys to them.
     *
     * @param  iterable<mixed>  $keys
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    protected function validateKeys(iterable $keys): array
    {
        $valid = [];

        foreach ($keys as $key) {
            $valid[] = \is_int($key) ? (string) $key : $this->validateKey($key);
        }

        return $valid;
    }
}

<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Laravel\Concerns;

use Relay\Relay;

use Illuminate\Redis\Connections\PhpRedisConnection;

/**
 * Relay-specific methods shared by the single and cluster connections.
 *
 * @mixin PhpRedisConnection
 */
trait InteractsWithRelay
{
    /**
     * Registers a new `flushed` event listener.
     *
     * @param  callable  $callback
     * @return bool
     */
    public function onFlushed(?callable $callback)
    {
        return $this->client->onFlushed($callback);
    }

    /**
     * Registers a new `invalidated` event listener.
     *
     * @param  callable  $callback
     * @param  ?string  $pattern
     * @return bool
     */
    public function onInvalidated(?callable $callback, ?string $pattern = null)
    {
        return $this->client->onInvalidated($callback, $pattern);
    }

    /**
     * Dispatches all pending events.
     *
     * @return int|false
     */
    public function dispatchEvents()
    {
        return $this->client->dispatchEvents();
    }

    /**
     * Adds ignore pattern(s). Matching keys will not be cached in memory.
     *
     * @param  string  $pattern,...
     * @return int
     */
    public function addIgnorePatterns(string ...$pattern)
    {
        return $this->client->addIgnorePatterns(...$pattern);
    }

    /**
     * Adds allow pattern(s). Only matching keys will be cached in memory.
     *
     * @param  string  $pattern,...
     * @return int
     */
    public function addAllowPatterns(string ...$pattern)
    {
        return $this->client->addAllowPatterns(...$pattern);
    }

    /**
     * Returns the connection's endpoint identifier.
     *
     * For a cluster connection an array of per-node identifiers is returned.
     *
     * @return string|array<mixed>|false
     */
    public function endpointId()
    {
        return $this->client->endpointId();
    }

    /**
     * Returns statistics about Relay.
     *
     * @return array<string, array<string, mixed>>
     */
    public function stats()
    {
        return $this->client->stats();
    }

    /**
     * Returns the number of bytes allocated, or `0` in client-only mode.
     *
     * @return int
     */
    public function maxMemory()
    {
        return $this->client->maxMemory();
    }

    /**
     * Flushes Relay's in-memory cache of all databases.
     * When given an endpoint, only that connection will be flushed.
     * When given an endpoint and database index, only that database
     * for that connection will be flushed.
     *
     * @param  ?string  $endpointId
     * @param  ?int  $db
     * @return bool
     */
    public function flushMemory(?string $endpointId = null, ?int $db = null)
    {
        return $this->client->flushMemory($endpointId, $db);
    }

    /**
     * Prepares the given values to be used with the `eval` command,
     * including serialization and compression.
     *
     * @param  array<int|string, string>  $values
     * @return array<int|string, string>
     */
    public function pack(array $values): array
    {
        return array_map([$this->client, '_pack'], $values);
    }

    /**
     * Determine if serialization is enabled.
     *
     * @return bool
     */
    public function serialized(): bool
    {
        return $this->client->getOption(Relay::OPT_SERIALIZER) !== Relay::SERIALIZER_NONE;
    }

    /**
     * Determine if compression is enabled.
     *
     * @return bool
     */
    public function compressed(): bool
    {
        return $this->client->getOption(Relay::OPT_COMPRESSION) !== Relay::COMPRESSION_NONE;
    }

    /**
     * Execute the given callback without serialization or compression.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withoutSerializationOrCompression(callable $callback)
    {
        $serializer = $this->client->getOption(Relay::OPT_SERIALIZER);
        $compression = $this->client->getOption(Relay::OPT_COMPRESSION);

        $this->client->setOption(Relay::OPT_SERIALIZER, Relay::SERIALIZER_NONE);
        $this->client->setOption(Relay::OPT_COMPRESSION, Relay::COMPRESSION_NONE);

        try {
            return $callback();
        } finally {
            $this->client->setOption(Relay::OPT_SERIALIZER, $serializer);
            $this->client->setOption(Relay::OPT_COMPRESSION, $compression);
        }
    }

    /**
     * Run a command against the Redis database.
     *
     * Relay returns `false` instead of throwing on `READONLY` errors, so
     * rebuild the client to reach the new primary after a failover.
     *
     * @param  string  $method
     * @param  array<mixed>  $parameters
     * @return mixed
     */
    public function command($method, array $parameters = [])
    {
        $result = parent::command($method, $parameters);

        if ($result === false && $this->connector && strpos((string) $this->client->getLastError(), 'READONLY') !== false) {
            if ($this->client instanceof Relay) {
                $this->client->close();
            }

            $this->client = call_user_func($this->connector);
        }

        return $result;
    }
}

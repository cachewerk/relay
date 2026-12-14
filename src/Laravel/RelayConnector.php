<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Laravel;

use InvalidArgumentException;

use Relay\Relay;
use Relay\Cluster;

use Illuminate\Support\Arr;
use Illuminate\Contracts\Redis\Connector;
use Illuminate\Redis\Connectors\PhpRedisConnector;

class RelayConnector extends PhpRedisConnector implements Connector
{
    /**
     * Create a new Relay connection.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $options
     * @return RelayConnection
     */
    public function connect(array $config, array $options)
    {
        /** @var array<string, mixed> $formattedOptions */
        $formattedOptions = Arr::pull($config, 'options', []);

        if (isset($config['prefix'])) {
            $formattedOptions['prefix'] = $config['prefix'];
        }

        $connector = function () use ($config, $options, $formattedOptions) {
            return $this->createClient(array_merge(
                $config, $options, (array) $formattedOptions
            ));
        };

        return new RelayConnection($connector(), $connector, $config);
    }

    /**
     * Create a new clustered Relay connection.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $clusterOptions
     * @param  array<string, mixed>  $options
     * @return RelayClusterConnection
     */
    public function connectToCluster(array $config, array $clusterOptions, array $options)
    {
        $options = array_merge($options, $clusterOptions, (array) Arr::pull($config, 'options', []));

        $connector = function () use ($config, $options) {
            return $this->createRedisClusterInstance(
                array_map([$this, 'buildClusterConnectionString'], $config), $options
            );
        };

        return new RelayClusterConnection($connector(), $connector, array_merge($config, [
            'command_retries' => is_numeric($retries = $options['command_retries'] ?? 0) ? (int) $retries : 0,
        ]));
    }

    /**
     * Build a single cluster seed string from an array.
     *
     * @param  array<string, string>  $server
     * @return string
     */
    protected function buildClusterConnectionString(array $server)
    {
        return sprintf('%s:%d', $this->formatHost($server), $server['port']);
    }

    /**
     * Create the Relay client instance.
     *
     * @param  array<int>  $config
     * @return Relay
     */
    protected function createClient(array $config)
    {
        $client = new Relay;

        $this->establishConnection($client, $config);

        $client->setOption(Relay::OPT_PHPREDIS_COMPATIBILITY, true);

        if (array_key_exists('max_retries', $config)) {
            $client->setOption(Relay::OPT_MAX_RETRIES, $config['max_retries']);
        }

        if (array_key_exists('backoff_algorithm', $config)) {
            $client->setOption(Relay::OPT_BACKOFF_ALGORITHM, $this->parseBackoffAlgorithm($config['backoff_algorithm']));
        }

        if (array_key_exists('backoff_base', $config)) {
            $client->setOption(Relay::OPT_BACKOFF_BASE, $config['backoff_base']);
        }

        if (array_key_exists('backoff_cap', $config)) {
            $client->setOption(Relay::OPT_BACKOFF_CAP, $config['backoff_cap']);
        }

        if (! empty($config['password'])) {
            if (isset($config['username']) && $config['username'] !== '' && is_string($config['password'])) {
                $client->auth([$config['username'], $config['password']]);
            } else {
                $client->auth($config['password']);
            }
        }

        if (isset($config['database'])) {
            $client->select((int) $config['database']);
        }

        if (! empty($config['prefix'])) {
            $client->setOption(Relay::OPT_PREFIX, $config['prefix']);
        }

        if (! empty($config['read_timeout'])) {
            $client->setOption(Relay::OPT_READ_TIMEOUT, $config['read_timeout']);
        }

        if (! empty($config['scan'])) {
            $client->setOption(Relay::OPT_SCAN, $config['scan']);
        }

        if (! empty($config['name'])) {
            $client->client('SETNAME', $config['name']);
        }

        if (array_key_exists('serializer', $config)) {
            $client->setOption(Relay::OPT_SERIALIZER, $config['serializer']);
        }

        if (array_key_exists('compression', $config)) {
            $client->setOption(Relay::OPT_COMPRESSION, $config['compression']);
        }

        if (array_key_exists('compression_level', $config)) {
            $client->setOption(Relay::OPT_COMPRESSION_LEVEL, $config['compression_level']);
        }

        if (! empty($config['tcp_keepalive'])) {
            $client->setOption(Relay::OPT_TCP_KEEPALIVE, $config['tcp_keepalive']);
        }

        if (defined('Relay\Relay::OPT_PACK_IGNORE_NUMBERS') && array_key_exists('pack_ignore_numbers', $config)) {
            $client->setOption(Relay::OPT_PACK_IGNORE_NUMBERS, $config['pack_ignore_numbers']);
        }

        return $client;
    }

    /**
     * Establish a connection with the Redis host.
     *
     * @param  Relay  $client
     * @param  array<string, mixed>  $config
     * @return void
     */
    protected function establishConnection($client, array $config)
    {
        $persistent = $config['persistent'] ?? false;

        $parameters = [
            $this->formatHost($config),
            is_scalar($config['port']) ? (int) $config['port'] : 0,
            is_scalar($timeout = Arr::get($config, 'timeout')) ? (float) $timeout : 0.0,
            $persistent && is_scalar($id = Arr::get($config, 'persistent_id')) ? (string) $id : null,
            is_scalar($interval = Arr::get($config, 'retry_interval')) ? (int) $interval : 0,
        ];

        $parameters[] = is_scalar($readTimeout = Arr::get($config, 'read_timeout')) ? (float) $readTimeout : 0.0;

        if (is_array($context = Arr::get($config, 'context'))) {
            $parameters[] = $this->normalizeContext($context);
        }

        $client->{$persistent ? 'pconnect' : 'connect'}(...$parameters);
    }

    /**
     * Create a new Relay cluster instance.
     *
     * @param  array<int, string>  $servers
     * @param  array<string, mixed>  $options
     * @return Cluster
     */
    protected function createRedisClusterInstance(array $servers, array $options)
    {
        $parameters = [
            null,
            array_values($servers),
            is_scalar($timeout = $options['timeout'] ?? 0) ? (float) $timeout : 0,
            is_scalar($readTimeout = $options['read_timeout'] ?? 0) ? (float) $readTimeout : 0,
            isset($options['persistent']) && $options['persistent'],
        ];

        $parameters[] = $this->formatClusterPassword($options);

        if (is_array($context = Arr::get($options, 'context'))) {
            $parameters[] = $this->normalizeClusterContext($context);
        }

        $client = new Cluster(...$parameters);

        $client->setOption(Relay::OPT_PHPREDIS_COMPATIBILITY, true);

        if (! empty($options['prefix'])) {
            $client->setOption(Relay::OPT_PREFIX, $options['prefix']);
        }

        if (! empty($options['scan'])) {
            $client->setOption(Relay::OPT_SCAN, $options['scan']);
        }

        if (! empty($options['failover'])) {
            $client->setOption(Cluster::OPT_SLAVE_FAILOVER, $options['failover']);
        }

        if (array_key_exists('serializer', $options)) {
            $client->setOption(Relay::OPT_SERIALIZER, $options['serializer']);
        }

        if (array_key_exists('compression', $options)) {
            $client->setOption(Relay::OPT_COMPRESSION, $options['compression']);
        }

        if (array_key_exists('compression_level', $options)) {
            $client->setOption(Relay::OPT_COMPRESSION_LEVEL, $options['compression_level']);
        }

        if (! empty($options['tcp_keepalive'])) {
            $client->setOption(Relay::OPT_TCP_KEEPALIVE, $options['tcp_keepalive']);
        }

        if (array_key_exists('max_retries', $options)) {
            $client->setOption(Relay::OPT_MAX_RETRIES, $options['max_retries']);
        }

        if (array_key_exists('backoff_algorithm', $options)) {
            $client->setOption(Relay::OPT_BACKOFF_ALGORITHM, $this->parseBackoffAlgorithm($options['backoff_algorithm']));
        }

        if (array_key_exists('backoff_base', $options)) {
            $client->setOption(Relay::OPT_BACKOFF_BASE, $options['backoff_base']);
        }

        if (array_key_exists('backoff_cap', $options)) {
            $client->setOption(Relay::OPT_BACKOFF_CAP, $options['backoff_cap']);
        }

        return $client;
    }

    /**
     * Parse a "friendly" backoff algorithm name into an integer.
     *
     * @param  mixed  $algorithm
     * @return int
     *
     * @throws InvalidArgumentException
     */
    protected function parseBackoffAlgorithm($algorithm)
    {
        if (is_int($algorithm)) {
            return $algorithm;
        }

        $algorithms = [
            'default' => Relay::BACKOFF_ALGORITHM_DEFAULT,
            'decorrelated_jitter' => Relay::BACKOFF_ALGORITHM_DECORRELATED_JITTER,
        ];

        // Algorithms added in newer Relay builds; guard so older extensions don't fatal on the constant.
        foreach (['full_jitter', 'equal_jitter', 'exponential', 'uniform', 'constant'] as $name) {
            $constant = 'Relay\Relay::BACKOFF_ALGORITHM_' . strtoupper($name);

            if (defined($constant)) {
                $algorithms[$name] = (int) constant($constant);
            }
        }

        if (is_string($algorithm) && isset($algorithms[$algorithm])) {
            return $algorithms[$algorithm];
        }

        throw new InvalidArgumentException(sprintf(
            'Algorithm [%s] is not a valid backoff algorithm.',
            is_scalar($algorithm) ? (string) $algorithm : gettype($algorithm)
        ));
    }

    /**
     * Normalize the SSL context for a single Relay connection.
     *
     * Relay::connect() expects the context as `['stream' => ['verify_peer' => false, ...]]`.
     *
     * @param  array<mixed, mixed>  $context
     * @return array<mixed, mixed>
     */
    protected function normalizeContext(array $context)
    {
        if (isset($context['stream'])) {
            return $context;
        }

        if (isset($context['ssl']) && is_array($context['ssl'])) {
            return ['stream' => $context['ssl']];
        }

        return ['stream' => $context];
    }

    /**
     * Normalize the SSL context for a Relay cluster connection.
     *
     * Relay\Cluster::__construct() expects a flat context `['verify_peer' => false, ...]`.
     *
     * @param  array<mixed, mixed>  $context
     * @return array<mixed, mixed>
     */
    protected function normalizeClusterContext(array $context)
    {
        if (isset($context['ssl']) && is_array($context['ssl'])) {
            return $context['ssl'];
        }

        if (isset($context['stream']) && is_array($context['stream'])) {
            return $context['stream'];
        }

        return $context;
    }

    /**
     * Format the password for a Relay cluster connection.
     *
     * @param  array<string, mixed>  $options
     * @return mixed
     */
    protected function formatClusterPassword(array $options)
    {
        $password = $options['password'] ?? null;

        if (isset($options['username']) && $options['username'] !== '' && is_string($password)) {
            return [$options['username'], $password];
        }

        return $password;
    }
}

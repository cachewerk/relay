# Relay session handler

```php
$relay = new Relay\Relay;
$relay->connect('127.0.0.1', 6379);

$handler = new CacheWerk\Relay\Session\RelaySessionHandler($relay);
$handler->register();
```

## Customizations

```php
$relay = new Relay\Relay;

$relay->connect(
    host: '127.0.0.1',
    port: 6379,

    // use a dedicated Redis database for session data
    database: 15,
);

// prefix session keys
$relay->setOption($relay::OPT_PREFIX, 'session:');

// compress session data
$relay->setOption($relay::OPT_COMPRESSION, $relay::COMPRESSION_LZF);
$relay->setOption($relay::OPT_SERIALIZER, $relay::SERIALIZER_IGBINARY);

// create session handler
$handler = new CacheWerk\Relay\Session\RelaySessionHandler($relay);

// tell PHP to use the session handler
$handler->register();
```

## Locking

Without locking, concurrent requests for the same session overwrite each other's changes. Relay's built-in session handler supports locking:

```ini
session.save_handler = relay
session.save_path = "tcp://127.0.0.1:6379"
relay.session.locking_enabled = 1
```

`RelaySessionHandler` can lock sessions too:

```php
$handler = new CacheWerk\Relay\Session\RelaySessionHandler($relay, locking: true);
```

It reads `relay.session.lock_expire`, `relay.session.lock_retries` and `relay.session.lock_wait_time`, which work like their phpredis equivalents. When the lock can't be acquired, `session_start()` fails.

# Relay PSR-16

A PSR-16 compatible cache using Relay. Requires PHP 8.0 or newer.

[PSR-16: Common Interface for Caching Libraries](https://www.php-fig.org/psr/psr-16/)

## Usage

```php
$relay = new Relay(host: '127.0.0.1', port: 6379);
$relay->setOption(Relay::OPT_SERIALIZER, Relay::SERIALIZER_PHP);

$cache = new RelayCache($relay);

$cache->get('users:count');
```

PSR-16 requires values to come back with the type they were stored with. Without a serializer, Redis stores every value as a string: `set('count', 5)` reads back as `'5'`, an array reads back as `'Array'`, and `null` reads back as `''`. Set `Relay::OPT_SERIALIZER` to `Relay::SERIALIZER_PHP` or `Relay::SERIALIZER_IGBINARY` before using the cache.

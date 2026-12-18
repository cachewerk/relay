<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Tests\Psr\SimpleCache;

use ArrayIterator;
use DateInterval;
use Relay\Relay;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\InvalidArgumentException;
use CacheWerk\Relay\Psr\SimpleCache\RelayCache;

class RelayCacheTest extends TestCase
{
    /**
     * @var Relay
     */
    protected Relay $relay;

    /**
     * @var RelayCache
     */
    protected RelayCache $cache;

    protected function setUp(): void
    {
        $this->relay = new Relay((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379));
        $this->relay->select(15);
        $this->relay->flushdb();

        $this->cache = new RelayCache($this->relay);
    }

    protected function tearDown(): void
    {
        $this->relay->flushdb();
        $this->relay->close();
    }

    public function test_get_returns_stored_value(): void
    {
        $this->relay->set('key', 'value');

        $this->assertSame('value', $this->cache->get('key'));
    }

    public function test_get_returns_default_for_missing_key(): void
    {
        $this->assertNull($this->cache->get('missing'));
        $this->assertSame('default', $this->cache->get('missing', 'default'));
    }

    public function test_get_returns_stored_false(): void
    {
        $this->relay->setOption(Relay::OPT_SERIALIZER, Relay::SERIALIZER_PHP);

        $this->assertTrue($this->cache->set('key', false));
        $this->assertFalse($this->cache->get('key', 'default'));
    }

    public function test_set_without_ttl_stores_without_expiry(): void
    {
        $this->assertTrue($this->cache->set('key', 'value'));
        $this->assertSame('value', $this->relay->get('key'));
        $this->assertSame(-1, $this->relay->ttl('key'));
    }

    public function test_set_with_ttl_stores_with_expiry(): void
    {
        $this->assertTrue($this->cache->set('key', 'value', 60));
        $this->assertSame('value', $this->relay->get('key'));
        $this->assertGreaterThan(0, $this->relay->ttl('key'));
    }

    public function test_set_with_date_interval_stores_with_expiry(): void
    {
        $this->assertTrue($this->cache->set('key', 'value', new DateInterval('PT1M')));
        $this->assertGreaterThan(50, $this->relay->ttl('key'));
    }

    public function test_set_with_zero_ttl_deletes_key(): void
    {
        $this->relay->set('key', 'old');

        $this->assertTrue($this->cache->set('key', 'new', 0));
        $this->assertSame(0, $this->relay->exists('key'));
    }

    public function test_set_with_zero_ttl_on_missing_key_succeeds(): void
    {
        $this->assertTrue($this->cache->set('key', 'value', 0));
    }

    public function test_set_with_negative_ttl_deletes_key(): void
    {
        $this->relay->set('key', 'old');

        $this->assertTrue($this->cache->set('key', 'new', -5));
        $this->assertSame(0, $this->relay->exists('key'));
    }

    public function test_set_with_negative_date_interval_deletes_key(): void
    {
        $this->relay->set('key', 'old');

        $this->assertTrue($this->cache->set('key', 'new', $this->negativeInterval()));
        $this->assertSame(0, $this->relay->exists('key'));
    }

    public function test_set_with_invalid_ttl_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->set('key', 'value', '60'); // @phpstan-ignore-line
    }

    public function test_delete_removes_key(): void
    {
        $this->relay->set('key', 'value');

        $this->assertTrue($this->cache->delete('key'));
        $this->assertSame(0, $this->relay->exists('key'));
    }

    public function test_delete_missing_key_succeeds(): void
    {
        $this->assertTrue($this->cache->delete('missing'));
    }

    public function test_has(): void
    {
        $this->relay->set('key', 'value');

        $this->assertTrue($this->cache->has('key'));
        $this->assertFalse($this->cache->has('missing'));
    }

    public function test_clear(): void
    {
        $this->relay->mset(['a' => '1', 'b' => '2']);

        $this->assertTrue($this->cache->clear());
        $this->assertSame(0, $this->relay->dbsize());
    }

    public function test_get_multiple_returns_values_keyed_by_key(): void
    {
        $this->relay->mset(['a' => 'A', 'b' => 'B']);

        $this->assertSame(
            ['a' => 'A', 'b' => 'B', 'missing' => 'default'],
            $this->cache->getMultiple(['a', 'b', 'missing'], 'default')
        );
    }

    public function test_get_multiple_accepts_traversable(): void
    {
        $this->relay->set('a', 'A');

        $this->assertSame(
            ['a' => 'A', 'missing' => null],
            $this->cache->getMultiple(new ArrayIterator(['a', 'missing']))
        );
    }

    public function test_get_multiple_ignores_input_keys(): void
    {
        $this->relay->set('a', 'A');

        $this->assertSame(
            ['a' => 'A', 'missing' => null],
            $this->cache->getMultiple(['x' => 'a', 'y' => 'missing'])
        );
    }

    public function test_get_multiple_with_no_keys_returns_empty_array(): void
    {
        $this->assertSame([], $this->cache->getMultiple([]));
    }

    public function test_get_multiple_keeps_stored_null(): void
    {
        $this->relay->setOption(Relay::OPT_SERIALIZER, Relay::SERIALIZER_PHP);
        $this->cache->set('key', null);

        $this->assertSame(['key' => null], $this->cache->getMultiple(['key'], 'default'));
    }

    public function test_set_multiple_without_ttl(): void
    {
        $this->assertTrue($this->cache->setMultiple(['a' => '1', 'b' => '2']));
        $this->assertSame(['1', '2'], $this->relay->mget(['a', 'b']));
        $this->assertSame(-1, $this->relay->ttl('a'));
    }

    public function test_set_multiple_with_ttl(): void
    {
        $this->assertTrue($this->cache->setMultiple(['a' => '1', 'b' => '2'], 60));
        $this->assertSame(['1', '2'], $this->relay->mget(['a', 'b']));
        $this->assertGreaterThan(0, $this->relay->ttl('a'));
    }

    public function test_set_multiple_with_date_interval(): void
    {
        $this->assertTrue($this->cache->setMultiple(['a' => '1'], new DateInterval('PT1M')));
        $this->assertGreaterThan(50, $this->relay->ttl('a'));
    }

    public function test_set_multiple_accepts_traversable_and_keeps_keys(): void
    {
        $this->assertTrue($this->cache->setMultiple(new ArrayIterator(['a' => '1', 'b' => '2'])));
        $this->assertSame(['1', '2'], $this->relay->mget(['a', 'b']));
    }

    public function test_set_multiple_accepts_generator_with_ttl(): void
    {
        $values = (function () {
            yield 'a' => '1';
            yield 'b' => '2';
        })();

        $this->assertTrue($this->cache->setMultiple($values, 60));
        $this->assertSame(['1', '2'], $this->relay->mget(['a', 'b']));
    }

    public function test_set_multiple_with_numeric_keys(): void
    {
        $this->assertTrue($this->cache->setMultiple(['123' => 'a']));
        $this->assertTrue($this->cache->setMultiple(['456' => 'b'], 60));
        $this->assertSame(['a', 'b'], $this->relay->mget(['123', '456']));
    }

    public function test_set_multiple_with_no_values_succeeds(): void
    {
        $this->assertTrue($this->cache->setMultiple([]));
        $this->assertTrue($this->cache->setMultiple([], 60));
        $this->assertTrue($this->cache->setMultiple([], 0));
    }

    public function test_set_multiple_with_zero_ttl_deletes_keys(): void
    {
        $this->relay->mset(['a' => 'old', 'b' => 'old', 'keep' => '1']);

        $this->assertTrue($this->cache->setMultiple(['a' => 'new', 'b' => 'new'], 0));
        $this->assertSame(['keep'], $this->relay->keys('*'));
    }

    public function test_set_multiple_with_negative_date_interval_deletes_keys(): void
    {
        $this->relay->mset(['a' => 'old', 'keep' => '1']);

        $this->assertTrue($this->cache->setMultiple(['a' => 'new'], $this->negativeInterval()));
        $this->assertSame(['keep'], $this->relay->keys('*'));
    }

    public function test_delete_multiple_removes_keys(): void
    {
        $this->relay->mset(['a' => '1', 'b' => '2']);

        $this->assertTrue($this->cache->deleteMultiple(['a', 'b']));
        $this->assertSame(0, $this->relay->exists('a', 'b'));
    }

    public function test_delete_multiple_accepts_traversable(): void
    {
        $this->relay->mset(['a' => '1', 'b' => '2']);

        $this->assertTrue($this->cache->deleteMultiple(new ArrayIterator(['a', 'b'])));
        $this->assertSame(0, $this->relay->exists('a', 'b'));
    }

    public function test_delete_multiple_missing_keys_succeeds(): void
    {
        $this->assertTrue($this->cache->deleteMultiple(['a', 'b']));
    }

    public function test_delete_multiple_with_no_keys_succeeds(): void
    {
        $this->assertTrue($this->cache->deleteMultiple([]));
    }

    public function test_get_rejects_empty_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->get('');
    }

    public function test_set_rejects_empty_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->set('', 'value');
    }

    public function test_has_rejects_non_string_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->has(true); // @phpstan-ignore-line
    }

    public function test_delete_rejects_null_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->delete(null); // @phpstan-ignore-line
    }

    public function test_get_multiple_rejects_invalid_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->getMultiple(['a', 2.5]); // @phpstan-ignore-line
    }

    public function test_get_multiple_accepts_int_keys(): void
    {
        $this->relay->set('1', 'one');

        $this->assertSame([1 => 'one'], $this->cache->getMultiple([1])); // @phpstan-ignore-line
    }

    public function test_set_multiple_rejects_invalid_traversable_key_before_writing(): void
    {
        $values = (function () {
            yield 'a' => 'A';
            yield null => 'B';
        })();

        try {
            $this->cache->setMultiple($values);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(0, $this->relay->dbsize());
        }
    }

    public function test_delete_multiple_rejects_invalid_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->deleteMultiple([['a']]); // @phpstan-ignore-line
    }

    protected function negativeInterval(): DateInterval
    {
        $interval = new DateInterval('PT1H');
        $interval->invert = 1;

        return $interval;
    }
}

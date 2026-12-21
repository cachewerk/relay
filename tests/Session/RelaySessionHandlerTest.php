<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Tests\Session;

use Relay\Relay;
use RuntimeException;
use PHPUnit\Framework\TestCase;
use CacheWerk\Relay\Session\RelaySessionHandler;

class RelaySessionHandlerTest extends TestCase
{
    /**
     * @var Relay
     */
    protected Relay $relay;

    /**
     * @var RelaySessionHandler
     */
    protected RelaySessionHandler $handler;

    /**
     * @var array<string, string|false>
     */
    protected array $ini = [];

    protected function setUp(): void
    {
        $this->relay = new Relay((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379));
        $this->relay->select(15);
        $this->relay->flushdb();

        $this->handler = new RelaySessionHandler($this->relay, 60);

        foreach (['relay.session.lock_expire', 'relay.session.lock_retries', 'relay.session.lock_wait_time', 'max_execution_time'] as $option) {
            $this->ini[$option] = ini_get($option);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->ini as $option => $value) {
            ini_set($option, (string) $value);
        }

        $this->relay->setOption(Relay::OPT_PREFIX, '');
        $this->relay->setOption(Relay::OPT_SERIALIZER, Relay::SERIALIZER_NONE);
        $this->relay->flushdb();
        $this->relay->close();
    }

    public function test_open_succeeds_when_connected(): void
    {
        $this->assertTrue($this->handler->open('', 'PHPSESSID'));
    }

    public function test_read_returns_stored_data(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $this->assertSame('a|i:1;', $this->handler->read('sid'));
    }

    public function test_read_returns_empty_string_for_missing_session(): void
    {
        $this->assertSame('', $this->handler->read('sid'));
    }

    public function test_read_returns_false_when_relay_fails(): void
    {
        $handler = new RelaySessionHandler(new Relay, 60);

        $this->assertFalse($handler->read('sid'));
    }

    public function test_write_stores_data_with_ttl(): void
    {
        $this->assertTrue($this->handler->write('sid', 'a|i:1;'));
        $this->assertSame('a|i:1;', $this->relay->get('sid'));
        $this->assertSame(60, $this->relay->ttl('sid'));
    }

    public function test_ttl_defaults_to_gc_maxlifetime(): void
    {
        $handler = new RelaySessionHandler($this->relay);

        $this->assertTrue($handler->write('sid', 'a|i:1;'));
        $this->assertSame((int) ini_get('session.gc_maxlifetime'), $this->relay->ttl('sid'));
    }

    public function test_destroy_deletes_session(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $this->assertTrue($this->handler->destroy('sid'));
        $this->assertSame(0, $this->relay->exists('sid'));
    }

    public function test_destroy_succeeds_for_missing_session(): void
    {
        $this->assertTrue($this->handler->destroy('sid'));
    }

    public function test_validate_id_returns_whether_session_exists(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $this->assertTrue($this->handler->validateId('sid'));
        $this->assertFalse($this->handler->validateId('missing'));
    }

    public function test_read_after_validate_id_returns_session_data(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $this->assertTrue($this->handler->validateId('sid'));
        $this->assertSame('a|i:1;', $this->handler->read('sid'));
    }

    public function test_update_timestamp_resets_ttl(): void
    {
        $this->relay->setex('sid', 10, 'a|i:1;');

        $this->assertTrue($this->handler->updateTimestamp('sid', 'a|i:1;'));
        $this->assertSame(60, $this->relay->ttl('sid'));
    }

    public function test_update_timestamp_does_not_recreate_session_deleted_after_read(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $this->assertSame('a|i:1;', $this->handler->read('sid'));
        $this->relay->del('sid');

        $this->assertTrue($this->handler->updateTimestamp('sid', 'a|i:1;'));
        $this->assertSame(0, $this->relay->exists('sid'));
    }

    public function test_update_timestamp_returns_false_when_relay_fails(): void
    {
        $handler = new RelaySessionHandler(new Relay, 60);

        $this->assertFalse($handler->updateTimestamp('sid', 'a|i:1;'));
    }

    public function test_gc_deletes_nothing(): void
    {
        $this->assertSame(0, $this->handler->gc(1440));
    }

    public function test_close_succeeds(): void
    {
        $this->assertTrue($this->handler->close());
    }

    public function test_read_does_not_lock_by_default(): void
    {
        $this->handler->read('sid');

        $this->assertSame(0, $this->relay->exists('sid_LOCK'));
    }

    public function test_locking_read_acquires_lock(): void
    {
        ini_set('relay.session.lock_expire', '5');

        $this->assertSame('', $this->lockingHandler()->read('sid'));
        $this->assertIsString($this->relay->get('sid_LOCK'));
        $this->assertGreaterThan(0, $this->relay->pttl('sid_LOCK'));
        $this->assertLessThanOrEqual(5000, $this->relay->pttl('sid_LOCK'));
    }

    public function test_locking_lock_expire_falls_back_to_max_execution_time(): void
    {
        ini_set('max_execution_time', '7');

        $this->lockingHandler()->read('sid');

        $this->assertGreaterThan(5000, $this->relay->pttl('sid_LOCK'));
        $this->assertLessThanOrEqual(7000, $this->relay->pttl('sid_LOCK'));
    }

    public function test_locking_lock_does_not_expire_without_expire_or_max_execution_time(): void
    {
        ini_set('max_execution_time', '0');

        $this->lockingHandler()->read('sid');

        $this->assertSame(-1, $this->relay->pttl('sid_LOCK'));
    }

    public function test_locking_read_fails_while_another_request_holds_lock(): void
    {
        $this->relay->set('sid', 'a|i:1;');
        $this->shortenLockWait();

        $this->assertSame('a|i:1;', $this->lockingHandler()->read('sid'));
        $this->assertFalse($this->lockingHandler()->read('sid'));
    }

    public function test_locking_read_succeeds_after_lock_is_released(): void
    {
        $this->relay->set('sid', 'a|i:1;');
        $this->shortenLockWait();

        $first = $this->lockingHandler();
        $first->read('sid');

        $this->assertTrue($first->close());
        $this->assertSame(0, $this->relay->exists('sid_LOCK'));
        $this->assertSame('a|i:1;', $this->lockingHandler()->read('sid'));
    }

    public function test_locking_write_stores_data_while_holding_lock(): void
    {
        $handler = $this->lockingHandler();
        $handler->read('sid');

        $this->assertTrue($handler->write('sid', 'a|i:1;'));
        $this->assertSame('a|i:1;', $this->relay->get('sid'));
        $this->assertSame(60, $this->relay->ttl('sid'));
    }

    public function test_locking_write_fails_after_lock_is_lost(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $handler = $this->lockingHandler();
        $handler->read('sid');
        $this->relay->set('sid_LOCK', 'another-request');

        $this->assertFalse($handler->write('sid', 'b|i:2;'));
        $this->assertSame('a|i:1;', $this->relay->get('sid'));
    }

    public function test_locking_write_fails_without_lock(): void
    {
        $this->assertFalse($this->lockingHandler()->write('sid', 'a|i:1;'));
        $this->assertSame(0, $this->relay->exists('sid'));
    }

    public function test_locking_close_keeps_lock_taken_over_by_another_request(): void
    {
        $handler = $this->lockingHandler();
        $handler->read('sid');
        $this->relay->set('sid_LOCK', 'another-request');

        $this->assertTrue($handler->close());
        $this->assertSame('another-request', $this->relay->get('sid_LOCK'));
    }

    public function test_locking_destroy_releases_lock(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $handler = $this->lockingHandler();
        $handler->read('sid');

        $this->assertTrue($handler->destroy('sid'));
        $this->assertSame(0, $this->relay->exists('sid', 'sid_LOCK'));
    }

    public function test_locking_destroy_deletes_session_after_lock_is_taken_over(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $handler = $this->lockingHandler();
        $handler->read('sid');
        $this->relay->set('sid_LOCK', 'another-request');

        $this->assertTrue($handler->destroy('sid'));
        $this->assertSame(0, $this->relay->exists('sid'));
        $this->assertSame('another-request', $this->relay->get('sid_LOCK'));
    }

    public function test_locking_read_ignores_data_prefetched_before_lock(): void
    {
        $this->relay->set('sid', 'a|i:1;');

        $handler = $this->lockingHandler();
        $handler->validateId('sid');
        $this->relay->set('sid', 'b|i:2;');

        $this->assertSame('b|i:2;', $handler->read('sid'));
    }

    public function test_locking_releases_previous_lock_when_reading_another_session(): void
    {
        $handler = $this->lockingHandler();
        $handler->read('old');
        $handler->read('new');

        $this->assertSame(0, $this->relay->exists('old_LOCK'));
        $this->assertSame(1, $this->relay->exists('new_LOCK'));
    }

    public function test_locking_uses_prefix_and_serializer(): void
    {
        $this->relay->setOption(Relay::OPT_PREFIX, 'session:');
        $this->relay->setOption(Relay::OPT_SERIALIZER, Relay::SERIALIZER_PHP);

        $handler = $this->lockingHandler();
        $handler->read('sid');

        $this->assertSame(1, $this->relay->exists('sid_LOCK'));
        $this->assertTrue($handler->write('sid', 'a|i:1;'));
        $this->assertTrue($handler->close());
        $this->assertSame('a|i:1;', $this->relay->get('sid'));
        $this->assertSame('a|i:1;', $this->lockingHandler()->read('sid'));
    }

    public function test_locking_read_returns_false_when_relay_fails(): void
    {
        $handler = new RelaySessionHandler(new Relay, 60, true);

        $this->assertFalse($handler->read('sid'));
    }

    public function test_session_ids_and_data_are_hidden_from_stack_traces(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('SensitiveParameter requires PHP 8.2.');
        }

        $ignoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        $relay = $this->createStub(Relay::class);
        $relay->method('expire')->willReturnCallback(fn () => throw new RuntimeException);
        $relay->method('setex')->willReturnCallback(fn () => throw new RuntimeException);
        $relay->method('set')->willReturnCallback(fn () => throw new RuntimeException);

        try {
            $this->assertSensitiveArguments(fn () => (new RelaySessionHandler($relay, 60))->updateTimestamp('sid', 'a|i:1;'), 'updateTimestamp', 2);
            $this->assertSensitiveArguments(fn () => (new RelaySessionHandler($relay, 60))->write('sid', 'a|i:1;'), 'write', 2);
            $this->assertSensitiveArguments(fn () => (new RelaySessionHandler($relay, 60, true))->read('sid'), 'acquireLock', 1);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }

    protected function assertSensitiveArguments(callable $callback, string $method, int $count): void
    {
        try {
            $callback();
            $this->fail('Expected an exception.');
        } catch (RuntimeException $exception) {
            $frames = array_values(array_filter($exception->getTrace(), fn ($frame) => $frame['function'] === $method));

            $this->assertCount($count, $frames[0]['args'] ?? []);

            foreach ($frames[0]['args'] ?? [] as $argument) {
                $this->assertInstanceOf(\SensitiveParameterValue::class, $argument);
            }
        }
    }

    protected function lockingHandler(): RelaySessionHandler
    {
        return new RelaySessionHandler($this->relay, 60, true);
    }

    protected function shortenLockWait(): void
    {
        ini_set('relay.session.lock_retries', '2');
        ini_set('relay.session.lock_wait_time', '1000');
    }
}

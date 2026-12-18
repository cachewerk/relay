<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Tests\Session;

use Relay\Relay;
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

    protected function setUp(): void
    {
        $this->relay = new Relay((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379));
        $this->relay->select(15);
        $this->relay->flushdb();

        $this->handler = new RelaySessionHandler($this->relay, 60);
    }

    protected function tearDown(): void
    {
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
}

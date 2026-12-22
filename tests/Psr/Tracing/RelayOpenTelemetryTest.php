<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Tests\Psr\Tracing;

use Relay\Relay;
use ErrorException;
use PHPUnit\Framework\TestCase;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use CacheWerk\Relay\Psr\Tracing\RelayOpenTelemetry;

class RelayOpenTelemetryTest extends TestCase
{
    /**
     * @var Relay
     */
    protected Relay $relay;

    /**
     * @var RelayOpenTelemetry
     */
    protected RelayOpenTelemetry $client;

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $spans = [];

    protected function setUp(): void
    {
        $this->relay = new Relay((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379));
        $this->relay->select(15);
        $this->relay->flushdb();

        $this->client = new RelayOpenTelemetry(fn () => $this->relay, $this->tracerProvider());
    }

    protected function tearDown(): void
    {
        $this->relay->flushdb();
        $this->relay->close();
    }

    public function test_span_records_command_name(): void
    {
        $this->relay->set('key', 'value');

        $this->assertSame('value', $this->client->get('key'));
        $this->assertSame('GET', $this->spans['Relay::get']['db.operation.name']);
        $this->assertSame('redis', $this->spans['Relay::get']['db.system.name']);
        $this->assertArrayNotHasKey('db.operation', $this->spans['Relay::get']);
        $this->assertArrayNotHasKey('db.system', $this->spans['Relay::get']);
    }

    public function test_array_arguments_are_passed_to_relay(): void
    {
        set_error_handler(function (int $level, string $message) {
            throw new ErrorException($message, 0, $level);
        });

        try {
            $this->assertTrue($this->client->set('key', 'value', ['EX' => 60]));
            $this->assertTrue($this->client->mset(['other' => 'value']));
        } finally {
            restore_error_handler();
        }

        $this->assertSame(60, $this->relay->ttl('key'));
        $this->assertSame('value', $this->relay->get('other'));
    }

    public function test_spans_do_not_record_arguments(): void
    {
        $iterator = null;

        $this->client->set('key', 'secret');
        $this->client->auth(['default', 'secret']);
        $this->client->scan($iterator, 'secret*');

        $this->assertArrayHasKey('Relay::scan', $this->spans);
        $this->assertStringNotContainsString('secret', (string) json_encode($this->spans));
    }

    protected function tracerProvider(): TracerProviderInterface
    {
        $name = '';

        $builder = $this->createStub(SpanBuilderInterface::class);
        $builder->method('setAttribute')->willReturnCallback(function (string $key, $value) use (&$name, &$builder) {
            $this->spans[$name][$key] = $value;

            return $builder;
        });
        $builder->method('setSpanKind')->willReturnSelf();
        $builder->method('startSpan')->willReturn($this->createStub(SpanInterface::class));

        $tracer = $this->createStub(TracerInterface::class);
        $tracer->method('spanBuilder')->willReturnCallback(function (string $spanName) use (&$name, $builder) {
            $name = $spanName;

            return $builder;
        });

        $provider = $this->createStub(TracerProviderInterface::class);
        $provider->method('getTracer')->willReturn($tracer);

        return $provider;
    }
}

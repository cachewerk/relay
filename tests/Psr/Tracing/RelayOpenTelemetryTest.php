<?php

declare(strict_types=1);

namespace CacheWerk\Relay\Tests\Psr\Tracing;

use Relay\Relay;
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

    public function test_statement_starts_with_command_name(): void
    {
        $this->relay->set('key', 'value');

        $this->assertSame('value', $this->client->get('key'));
        $this->assertSame('GET', $this->spans['Relay::get']['db.operation']);
        $this->assertSame('GET "key"', $this->spans['Relay::get']['db.statement']);
    }

    public function test_statement_encodes_array_arguments(): void
    {
        $this->assertTrue($this->client->set('key', 'value', ['EX' => 60]));
        $this->assertTrue($this->client->mset(['other' => 'value']));

        $this->assertSame(60, $this->relay->ttl('key'));
        $this->assertSame('value', $this->relay->get('other'));
        $this->assertSame('SET "key" "value" {"EX":60}', $this->spans['Relay::set']['db.statement']);
        $this->assertSame('MSET {"other":"value"}', $this->spans['Relay::mset']['db.statement']);
    }

    public function test_statement_hides_credential_arguments(): void
    {
        $this->assertTrue($this->client->auth(['default', 'secret']));
        $this->assertIsArray($this->client->config('GET', 'maxmemory'));

        $this->assertSame('AUTH ?', $this->spans['Relay::auth']['db.statement']);
        $this->assertSame('CONFIG ?', $this->spans['Relay::config']['db.statement']);

        $this->client->rawCommand('AUTH', 'default', 'secret');
        $this->assertSame('RAWCOMMAND ?', $this->spans['Relay::rawcommand']['db.statement']);

        $this->client->rawCommand('GET', 'key');
        $this->assertSame('RAWCOMMAND "GET" "key"', $this->spans['Relay::rawcommand']['db.statement']);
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

<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Failover;

use App\Services\Ai\Failover\ModelHealthRegistry;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

#[CoversClass(ModelHealthRegistry::class)]
class ModelHealthRegistryTest extends TestCase
{
    private ModelHealthRegistry $sut;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'model_providers.failover.failure_threshold' => 2,
            'model_providers.failover.cooldown_seconds' => 300,
        ]);

        $this->sut = new ModelHealthRegistry($this->createMock(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }

    public function testItTreatsAnUnknownModelAsAvailable(): void
    {
        self::assertTrue($this->sut->isAvailable('never-seen'));
        self::assertNull($this->sut->state('never-seen'));
    }

    public function testItKeepsAModelAvailableBelowTheFailureThreshold(): void
    {
        $this->sut->recordFailure('flaky');

        self::assertTrue($this->sut->isAvailable('flaky'));
        self::assertSame(1, $this->sut->state('flaky')['failures']);
        self::assertSame(0, $this->sut->state('flaky')['open_until']);
    }

    public function testItOpensTheCircuitAtTheFailureThreshold(): void
    {
        $this->sut->recordFailure('broken');
        $this->sut->recordFailure('broken');

        self::assertFalse($this->sut->isAvailable('broken'));
        self::assertSame(2, $this->sut->state('broken')['failures']);
        self::assertGreaterThan(0, $this->sut->state('broken')['open_until']);
    }

    public function testItAllowsAHalfOpenProbeAfterTheCooldown(): void
    {
        $this->sut->recordFailure('broken');
        $this->sut->recordFailure('broken');

        self::assertFalse($this->sut->isAvailable('broken'));

        $this->travel(301)->seconds();

        self::assertTrue($this->sut->isAvailable('broken'));
    }

    public function testASuccessfulRequestClearsTheFailureState(): void
    {
        $this->sut->recordFailure('flaky');

        $this->sut->recordSuccess('flaky');

        self::assertNull($this->sut->state('flaky'));
        self::assertTrue($this->sut->isAvailable('flaky'));
    }

    public function testASuccessResetsASubThresholdFailureCounter(): void
    {
        config(['model_providers.failover.failure_threshold' => 2]);

        $this->sut->recordFailure('flaky');
        $this->sut->recordSuccess('flaky');
        $this->sut->recordFailure('flaky');

        self::assertTrue($this->sut->isAvailable('flaky'));
        self::assertSame(1, $this->sut->state('flaky')['failures']);
    }

    public function testItUsesTheConfiguredCooldown(): void
    {
        config(['model_providers.failover.cooldown_seconds' => 10]);
        $this->sut->recordFailure('broken');
        $this->sut->recordFailure('broken');

        $openUntil = $this->sut->state('broken')['open_until'];
        $expected = now()->getTimestamp() + 10;

        self::assertGreaterThanOrEqual($expected - 1, $openUntil);
        self::assertLessThanOrEqual($expected + 1, $openUntil);
    }
}

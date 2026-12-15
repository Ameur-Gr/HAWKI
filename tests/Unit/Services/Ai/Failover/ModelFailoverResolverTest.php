<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Failover;

use App\Models\Ai\AiModel;
use App\Services\Ai\Failover\ModelFailoverResolver;
use App\Services\Ai\Failover\ModelHealthRegistry;
use App\Services\Ai\Models\Repositories\AiModelRepository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

#[CoversClass(ModelFailoverResolver::class)]
class ModelFailoverResolverTest extends TestCase
{
    private AiModelRepository&MockObject $modelRepository;
    private ModelHealthRegistry $healthRegistry;
    private ModelFailoverResolver $sut;

    /**
     * @var list<string>
     */
    private array $existingModelIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'model_providers.failover.enabled' => true,
            'model_providers.failover.chain' => ['fallback-a', 'fallback-b'],
            'model_providers.failover.failure_threshold' => 1,
            'model_providers.failover.cooldown_seconds' => 300,
        ]);

        $logger = $this->createMock(LoggerInterface::class);

        $this->modelRepository = $this->createMock(AiModelRepository::class);
        $this->modelRepository
            ->method('findOne')
            ->willReturnCallback(function (mixed $modelId): ?AiModel {
                if (!\in_array($modelId, $this->existingModelIds, true)) {
                    return null;
                }

                $model = new AiModel();
                $model->model_id = (string) $modelId;

                return $model;
            });

        $this->healthRegistry = new ModelHealthRegistry($logger);

        $this->sut = new ModelFailoverResolver(
            $this->modelRepository,
            $this->healthRegistry,
            $logger,
        );
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }

    public function testItReturnsOnlyTheRequestedModelWhenFailoverIsDisabled(): void
    {
        config(['model_providers.failover.enabled' => false]);
        $this->existingModelIds = ['primary'];

        $this->modelRepository->expects($this->never())->method('findOne');

        self::assertSame(['primary'], $this->sut->candidates('primary'));
    }

    public function testItAppendsTheConfiguredChainInOrder(): void
    {
        $this->existingModelIds = ['primary', 'fallback-a', 'fallback-b'];

        self::assertSame(
            ['primary', 'fallback-a', 'fallback-b'],
            $this->sut->candidates('primary'),
        );
    }

    public function testItDeduplicatesTheRequestedModelAndTheChain(): void
    {
        config(['model_providers.failover.chain' => ['primary', 'fallback-a', 'fallback-a']]);
        $this->existingModelIds = ['primary', 'fallback-a'];

        self::assertSame(
            ['primary', 'fallback-a'],
            $this->sut->candidates('primary'),
        );
    }

    public function testItSkipsUnknownModels(): void
    {
        $this->existingModelIds = ['primary', 'fallback-b'];

        self::assertSame(
            ['primary', 'fallback-b'],
            $this->sut->candidates('primary'),
        );
    }

    public function testItMovesUnhealthyModelsBehindHealthyOnes(): void
    {
        $this->existingModelIds = ['primary', 'fallback-a', 'fallback-b'];
        $this->healthRegistry->recordFailure('primary');

        self::assertSame(
            ['fallback-a', 'fallback-b', 'primary'],
            $this->sut->candidates('primary'),
        );
    }

    public function testItReturnsUnhealthyModelsWhenNoHealthyModelExists(): void
    {
        $this->existingModelIds = ['primary', 'fallback-a', 'fallback-b'];
        $this->healthRegistry->recordFailure('primary');
        $this->healthRegistry->recordFailure('fallback-a');
        $this->healthRegistry->recordFailure('fallback-b');

        self::assertSame(
            ['primary', 'fallback-a', 'fallback-b'],
            $this->sut->candidates('primary'),
        );
    }

    public function testItFallsBackWhenTheRequestedModelIsUnknown(): void
    {
        $this->existingModelIds = ['fallback-a'];

        self::assertSame(['fallback-a'], $this->sut->candidates('deleted-model'));
    }

    public function testItReturnsAnEmptyListWhenNoCandidateExists(): void
    {
        $this->existingModelIds = [];

        self::assertSame([], $this->sut->candidates('deleted-model'));
    }

    public function testItWorksWithoutAConfiguredChain(): void
    {
        config(['model_providers.failover.chain' => []]);
        $this->existingModelIds = ['primary'];

        self::assertSame(['primary'], $this->sut->candidates('primary'));
    }

    public function testItPreservesNumericModelIdsAsStrings(): void
    {
        config(['model_providers.failover.chain' => ['456']]);
        $this->existingModelIds = ['123', '456'];

        self::assertSame(['123', '456'], $this->sut->candidates('123'));
    }

    public function testItIgnoresBlankChainEntries(): void
    {
        config(['model_providers.failover.chain' => ['', '  ', 'fallback-a']]);
        $this->existingModelIds = ['primary', 'fallback-a'];

        self::assertSame(
            ['primary', 'fallback-a'],
            $this->sut->candidates('primary'),
        );
    }
}

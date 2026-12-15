<?php

declare(strict_types=1);

namespace App\Services\Ai\Failover;

use App\Services\Ai\Models\Repositories\AiModelRepository;
use Psr\Log\LoggerInterface;

/**
 * Builds the ordered list of models that may serve a request.
 *
 * The requested model is considered first, then the configured failover chain
 * is appended in order. Duplicates are removed, and models that are unknown,
 * inactive or not allowed for the current usage type are skipped.
 *
 * Models behind an open circuit are moved to the end of the list instead of
 * being dropped entirely: a circuit is an optimisation, not a hard block, and
 * if every healthy candidate fails the request is better off trying a model
 * that may have recovered in the meantime.
 */
readonly class ModelFailoverResolver
{
    public function __construct(
        private AiModelRepository $modelRepository,
        private ModelHealthRegistry $healthRegistry,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<string> ordered model IDs to try, starting with the requested model
     */
    public function candidates(string $requestedModelId): array
    {
        if (!$this->isEnabled()) {
            return [$requestedModelId];
        }

        $modelIds = [];
        $seen = [];

        foreach ([$requestedModelId, ...$this->chain()] as $modelId) {
            if (!\is_string($modelId) || '' === $modelId) {
                continue;
            }

            // Preserve order while removing duplicates. Keep the ID as a list
            // value: numeric strings must not be cast to integers as array keys.
            if (isset($seen[$modelId])) {
                continue;
            }

            $seen[$modelId] = true;
            $modelIds[] = $modelId;
        }

        $healthy = [];
        $unhealthy = [];

        foreach ($modelIds as $modelId) {
            if ($this->modelRepository->findOne($modelId) === null) {
                $this->logger->info('AI failover: skipping unknown, inactive or disallowed model', [
                    'model' => $modelId,
                ]);

                continue;
            }

            if ($this->healthRegistry->isAvailable($modelId)) {
                $healthy[] = $modelId;
            } else {
                $unhealthy[] = $modelId;
            }
        }

        if ([] !== $healthy) {
            if ([] !== $unhealthy) {
                $this->logger->info('AI failover: deferring models with an open circuit', [
                    'models' => $unhealthy,
                ]);
            }

            return [...$healthy, ...$unhealthy];
        }

        return $unhealthy;
    }

    private function isEnabled(): bool
    {
        return (bool) config('model_providers.failover.enabled', false);
    }

    /**
     * @return list<string>
     */
    private function chain(): array
    {
        $chain = config('model_providers.failover.chain', []);

        if (!\is_array($chain)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($modelId) => \is_string($modelId) ? trim($modelId) : '', $chain),
            static fn (string $modelId) => '' !== $modelId,
        ));
    }
}

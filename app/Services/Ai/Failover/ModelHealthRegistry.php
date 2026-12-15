<?php

declare(strict_types=1);

namespace App\Services\Ai\Failover;

use Illuminate\Support\Facades\Cache;
use Psr\Log\LoggerInterface;

/**
 * Cache-backed circuit breaker for AI models.
 *
 * Every model starts healthy. A failure increments its failure counter; once the
 * configured threshold is reached the model is tried only after healthy candidates
 * for the configured cooldown period. After the cooldown the model is tried again
 * (half-open). A successful request clears the state, so a recovered model is used
 * again immediately.
 *
 * The state lives in the shared cache so that all application pods observe the
 * same circuit. With the production cache store (`database`) this works across
 * replicas without any additional infrastructure.
 */
readonly class ModelHealthRegistry
{
    private const string KEY_PREFIX = 'ai:failover:health:';

    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * Returns false while the model's circuit is open.
     *
     * Models without state are always available. A model whose cooldown has
     * elapsed is available again (half-open), so the next request can probe it.
     */
    public function isAvailable(string $modelId): bool
    {
        try {
            $state = Cache::get($this->key($modelId));
        } catch (\Throwable $e) {
            // A cache outage must never stop AI requests.
            $this->logger->error('Could not read AI model health state', [
                'model' => $modelId,
                'exception' => $e,
            ]);

            return true;
        }

        if (!\is_array($state)) {
            return true;
        }

        return (int) ($state['open_until'] ?? 0) <= $this->now();
    }

    /**
     * Records a failed attempt and opens the circuit once the threshold is reached.
     */
    public function recordFailure(string $modelId): void
    {
        try {
            $key = $this->key($modelId);
            $state = Cache::get($key);
            $failures = (\is_array($state) ? (int) ($state['failures'] ?? 0) : 0) + 1;

            $threshold = max(1, (int) config('model_providers.failover.failure_threshold', 2));
            $cooldown = max(1, (int) config('model_providers.failover.cooldown_seconds', 300));
            $openUntil = $failures >= $threshold ? $this->now() + $cooldown : 0;

            Cache::put($key, [
                'model_id' => $modelId,
                'failures' => $failures,
                'open_until' => $openUntil,
            ], now()->addSeconds(max(3600, $cooldown * 2)));
        } catch (\Throwable $e) {
            // Health tracking is best-effort; never fail the AI request over it.
            $this->logger->error('Could not record AI model failure', [
                'model' => $modelId,
                'exception' => $e,
            ]);

            return;
        }

        if (0 < $openUntil) {
            $this->logger->warning('AI model circuit opened after repeated failures', [
                'model' => $modelId,
                'failures' => $failures,
                'open_until' => date(\DATE_ATOM, $openUntil),
            ]);
        }
    }

    /**
     * Clears the failure state after a successful request.
     */
    public function recordSuccess(string $modelId): void
    {
        try {
            $wasOpen = Cache::has($this->key($modelId));

            Cache::forget($this->key($modelId));
        } catch (\Throwable $e) {
            // Health tracking is best-effort; never fail the AI request over it.
            $this->logger->error('Could not clear AI model failure state', [
                'model' => $modelId,
                'exception' => $e,
            ]);

            return;
        }

        if ($wasOpen) {
            $this->logger->info('AI model circuit closed after a successful request', [
                'model' => $modelId,
            ]);
        }
    }

    /**
     * Returns the raw state for diagnostics and tests, or null when the model is healthy.
     *
     * @return null|array{model_id: string, failures: int, open_until: int}
     */
    public function state(string $modelId): ?array
    {
        try {
            $state = Cache::get($this->key($modelId));
        } catch (\Throwable $e) {
            $this->logger->error('Could not read AI model health state', [
                'model' => $modelId,
                'exception' => $e,
            ]);

            return null;
        }

        return \is_array($state) ? $state : null;
    }

    private function key(string $modelId): string
    {
        return self::KEY_PREFIX . sha1($modelId);
    }

    private function now(): int
    {
        return now()->getTimestamp();
    }
}

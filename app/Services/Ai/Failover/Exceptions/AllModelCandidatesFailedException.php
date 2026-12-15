<?php

declare(strict_types=1);

namespace App\Services\Ai\Failover\Exceptions;

/**
 * Thrown when every candidate model failed before producing any output.
 *
 * Carries the requested model and the models that were actually tried so that
 * controllers can log a useful diagnosis without having to rebuild the list.
 */
class AllModelCandidatesFailedException extends \RuntimeException
{
    /**
     * @param list<string> $triedModelIds
     */
    public function __construct(
        public readonly string $requestedModelId,
        public readonly array $triedModelIds,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf(
                'All AI model candidates failed. Requested: "%s". Tried: %s.',
                $requestedModelId,
                [] === $triedModelIds ? 'none' : '"' . implode('", "', $triedModelIds) . '"',
            ),
            0,
            $previous,
        );
    }
}

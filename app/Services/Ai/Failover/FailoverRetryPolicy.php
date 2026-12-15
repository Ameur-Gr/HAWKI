<?php

declare(strict_types=1);

namespace App\Services\Ai\Failover;

use App\Services\Ai\Agents\Exceptions\AgentNotResolvedException;
use App\Services\Ai\Agents\Exceptions\InvalidLegacyRequestPayloadException;
use App\Services\Ai\Exceptions\ModelNotInPayloadException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Validation\ValidationException;

/**
 * Decides whether a failed model attempt may be retried with another model.
 *
 * Application-level validation, authentication and authorisation errors are
 * not model-specific: another model would fail in exactly the same way, so
 * they are surfaced to the caller immediately. Provider errors (including
 * provider-side 4xx responses) and connection problems may be model-specific
 * and are worth retrying with the next candidate.
 *
 * Request-shape failures are retried but do not count against a model's
 * circuit, because a bad prompt must not take healthy models out of rotation.
 */
readonly class FailoverRetryPolicy
{
    public function isRetryable(\Throwable $exception): bool
    {
        return !(
            $exception instanceof ValidationException
            || $exception instanceof AuthenticationException
            || $exception instanceof AuthorizationException
            || $exception instanceof InvalidLegacyRequestPayloadException
            || $exception instanceof ModelNotInPayloadException
            || $exception instanceof AgentNotResolvedException
        );
    }

    /**
     * Decides whether a failure should also count against the model's circuit.
     *
     * A malformed request is retried with the next model (a different model may
     * accept the parameters), but it must not mark healthy models as broken:
     * otherwise a few bad prompts could take every model out of rotation.
     */
    public function shouldAffectModelHealth(\Throwable $exception): bool
    {
        if (!$this->isRetryable($exception)) {
            return false;
        }

        if ($exception instanceof RequestException) {
            // 400/409/413/415/422 describe the request, not the model.
            return !\in_array($exception->response->status(), [400, 409, 413, 415, 422], true);
        }

        return true;
    }

    /**
     * Decides whether a provider error event emitted inside a stream is about
     * the request rather than the model's health.
     */
    public function isStreamErrorRequestLevel(string $type, string $message): bool
    {
        $haystack = strtolower($type . ' ' . $message);

        foreach ([
            'invalid_request',
            'invalid request',
            'context_length',
            'context length',
            'maximum context',
            'content_filter',
            'content filter',
            'content_policy',
            'content policy',
            'safety',
            'max_tokens',
            'token limit',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}

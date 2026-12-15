<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Failover;

use App\Services\Ai\Agents\Exceptions\AgentNotResolvedException;
use App\Services\Ai\Agents\Exceptions\InvalidLegacyRequestPayloadException;
use App\Services\Ai\Exceptions\ModelNotInPayloadException;
use App\Services\Ai\Failover\FailoverRetryPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

#[CoversClass(FailoverRetryPolicy::class)]
class FailoverRetryPolicyTest extends TestCase
{
    private FailoverRetryPolicy $sut;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sut = new FailoverRetryPolicy();
    }

    #[DataProvider('retryableExceptions')]
    public function testItRetriesModelSpecificFailures(\Throwable $exception): void
    {
        self::assertTrue($this->sut->isRetryable($exception));
    }

    public static function retryableExceptions(): iterable
    {
        yield 'generic runtime error' => [new \RuntimeException('provider exploded')];

        yield 'connection error' => [new ConnectionException('connection reset')];

        yield 'invalid argument' => [new \InvalidArgumentException('bad model parameter')];
    }

    public function testItDoesNotRetryRequestShapeOrAuthFailures(): void
    {
        $exceptions = [
            'validation' => ValidationException::withMessages(['payload' => 'invalid']),
            'authentication' => new AuthenticationException('unauthenticated'),
            'authorization' => new AuthorizationException('forbidden'),
            'invalid legacy payload' => InvalidLegacyRequestPayloadException::forMissingSystemInstructions(),
            'model not in payload' => new ModelNotInPayloadException(['messages' => []]),
            'agent not resolved' => AgentNotResolvedException::forRequestType('unknown'),
        ];

        foreach ($exceptions as $name => $exception) {
            self::assertFalse($this->sut->isRetryable($exception), $name);
        }
    }

    public function testMalformedRequestsDoNotOpenTheCircuit(): void
    {
        foreach ([400, 409, 413, 415, 422] as $status) {
            self::assertFalse(
                $this->sut->shouldAffectModelHealth($this->requestException($status)),
                'Status ' . $status . ' must not count as a model failure.',
            );
        }
    }

    public function testProviderAndAvailabilityErrorsOpenTheCircuit(): void
    {
        foreach ([401, 403, 404, 408, 429, 500, 502, 503, 504] as $status) {
            self::assertTrue(
                $this->sut->shouldAffectModelHealth($this->requestException($status)),
                'Status ' . $status . ' must count as a model failure.',
            );
        }
    }

    public function testTerminalRequestErrorsNeverOpenTheCircuit(): void
    {
        self::assertFalse($this->sut->shouldAffectModelHealth(InvalidLegacyRequestPayloadException::forMissingSystemInstructions()));
    }

    public function testItRecognisesRequestLevelStreamErrors(): void
    {
        self::assertTrue($this->sut->isStreamErrorRequestLevel(
            'invalid_request_error',
            'This model\'s maximum context length is 8192 tokens.',
        ));
        self::assertTrue($this->sut->isStreamErrorRequestLevel(
            'content_filter',
            'The response was filtered by the provider.',
        ));
    }

    public function testItTreatsProviderStreamErrorsAsModelHealthFailures(): void
    {
        self::assertFalse($this->sut->isStreamErrorRequestLevel(
            'provider_error',
            'The upstream provider is unavailable.',
        ));
    }

    private function requestException(int $status): RequestException
    {
        return new RequestException(new Response(new \GuzzleHttp\Psr7\Response($status)));
    }
}

<?php

namespace App\Http\Controllers;

use App\Events\RoomMessageEvent;
use App\Jobs\SendMessage;
use App\Models\Ai\AiModel;
use App\Models\Room;
use App\Services\Ai\Agents\Contracts\AgentInterface;
use App\Services\Ai\AiService;
use App\Services\Ai\Failover\Exceptions\AllModelCandidatesFailedException;
use App\Services\Ai\Failover\FailoverRetryPolicy;
use App\Services\Ai\Failover\ModelFailoverResolver;
use App\Services\Ai\Failover\ModelHealthRegistry;
use App\Services\Ai\UsageAnalyzerService;
use App\Services\Chat\Events\RoomAiWritingEndedEvent;
use App\Services\Chat\Events\RoomAiWritingStartedEvent;
use App\Services\Chat\Message\Handlers\GroupMessageHandler;
use App\Services\ExternalContent\CitationUrlCleaner;
use App\Services\Storage\AvatarStorageService;
use App\Services\Users\Repositories\UserRepository;
use Hawk\HawkiCrypto\SymmetricCrypto;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Streaming\Events\Citation;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Laravel\Ai\Streaming\Events\ToolResult;
use Psr\Log\LoggerInterface;

class StreamController extends Controller
{
    public function __construct(
        private readonly UsageAnalyzerService $usageAnalyzer,
        private readonly AiService            $aiService,
        private readonly AvatarStorageService $avatarStorage,
        private readonly GroupMessageHandler  $groupMessageHandler,
        private readonly LoggerInterface      $logger,
        private readonly UserRepository       $userRepository,
        private readonly CitationUrlCleaner   $citationCleaner,
        private readonly ModelFailoverResolver $failoverResolver,
        private readonly ModelHealthRegistry   $healthRegistry,
        private readonly FailoverRetryPolicy   $failoverPolicy
    )
    {
    }

    public function handleExternalRequest(Request $request)
    {
        // Find out user model
        $user = Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        try {
            // Validate request data
            $validatedData = $request->validate([
                'payload.model' => 'required|string',
                'payload.messages' => 'required|array',
                'payload.messages.*.role' => 'required|string',
                'payload.messages.*.content' => 'required|array',
                'payload.messages.*.content.text' => 'required|string',
            ]);
        } catch (ValidationException $e) {
            // Return detailed validation error response
            return response()->json([
                'success' => false,
                'message' => 'Validation Error',
                'errors' => $e->errors()
            ], 422);
        }

        // Handle standard response
        try {
            [$agent, $response] = $this->sendWithFailover($validatedData);
        } catch (AllModelCandidatesFailedException $e) {
            $this->logger->error('All AI models failed for external request', [
                'exception' => $e,
                'requested_model' => $e->requestedModelId,
                'tried_models' => $e->triedModelIds,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The requested AI model is currently unavailable. Please try again later.',
            ], 503);
        }

        // Record usage
        $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'api');

        // Return response to client
        return response()->json([
            'success' => true,
            'content' => $response->text,
            'model' => $agent->getContext()->model->model_id,
        ]);
    }

    /**
     * Handle AI connection requests using the new architecture
     */
    public function handleAiConnectionRequest(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'payload.model' => 'required|string',
                'payload.stream' => 'required|boolean',
                'payload.messages' => 'required|array',
                'payload.messages.*.role' => 'required|string',
                'payload.messages.*.content' => 'required|array',
                'payload.messages.*.content.text' => 'nullable|string',
                'payload.messages.*.content.attachments' => 'nullable|array',
                'payload.tools' => 'nullable|array',
                'payload.params' => 'nullable|array',

                'broadcast' => 'required|boolean',
                'isUpdate' => 'nullable|boolean',
                'messageId' => 'nullable|string',
                'threadIndex' => 'nullable|int',
                'slug' => 'nullable|string',
                'key' => 'nullable|string',
            ]);

            // Ensure that nullable fields are set to default values if not provided
            foreach ($validatedData['payload']['messages'] as &$message) {
                if (isset($message['content']['text']) && !is_string($message['content']['text'])) {
                    $message['content']['text'] = '';
                }
                if (isset($message['content']['attachments']) && !is_array($message['content']['attachments'])) {
                    $message['content']['attachments'] = [];
                }
            }
            unset($message);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation Error',
                'errors' => $e->errors()
            ], 422);
        }

        if ($validatedData['broadcast']) {
            if (!config('features.rooms')) {
                return response()->json(['error' => 'Module not valid!'], 404);
            }

            $room = Room::where('slug', $validatedData['slug'])->firstOrFail();

            $model = null;
            foreach ($this->failoverResolver->candidates((string)$validatedData['payload']['model']) as $candidateModelId) {
                $model = $this->aiService->getModels()->findOne($candidateModelId);
                if ($model !== null) {
                    break;
                }
            }

            if ($model === null) {
                return response()->json(['error' => 'The requested model is not available.'], 400);
            }

            RoomAiWritingStartedEvent::dispatch($room, $model);

            // Broadcast initial generation status immediately
            broadcast(new RoomMessageEvent([
                'type' => 'status',
                'data' => [
                    'slug' => $room->slug,
                    'isGenerating' => true,
                    'model' => $validatedData['payload']['model']
                ]
            ]));

            // We want the request to be handled after the response is sent,
            // so we register a shutdown function to handle the group chat request
            // This allows the client to receive a response immediately while processing continues in the background
            // This is useful for group chat requests where we don't want to block the client waiting for the AI response
            // and we want to handle the request asynchronously.
            // Note: This is not the best practice and should be migrated into a proper job queue in the future.
            register_shutdown_function(function () use ($validatedData) {
                $this->handleGroupChatRequest($validatedData);
            });

            return response()->json(['success' => true]);
        }

        if ($validatedData['payload']['stream'] === false) {
            return response()->json($this->handleNonStreamingRequest($validatedData));
        }

        $requestId = Str::uuid()->toString();

        try {
            return response()->stream(
                callback: function () use ($validatedData, $requestId) {
                    try {
                        yield from $this->handleStreamingRequest($validatedData, $requestId);
                    } catch (RequestException $e) {
                        $this->logger->error('RequestException escaped the streaming response', [
                            'request_id' => $requestId,
                            'exception' => $e,
                            'response' => $e->response->body(),
                        ]);
                        yield $this->formatStreamError(
                            'There was an error while sending your request to the AI agent. Please try again later.',
                            $requestId
                        );
                    } catch (\Throwable $e) {
                        $this->logger->error('Unexpected error escaped the streaming response', [
                            'request_id' => $requestId,
                            'exception' => $e,
                        ]);
                        yield $this->formatStreamError(
                            'There was an error while sending your request to the AI agent. Please try again later.',
                            $requestId
                        );
                    }
                },
                headers: [
                    'Content-Type' => 'text/event-stream',
                    'Cache-Control' => 'no-cache, no-transform',
                    'Connection' => 'keep-alive',
                    'X-Accel-Buffering' => 'no',
                    'X-Request-Id' => $requestId,
                    'Access-Control-Allow-Origin' => '*'
                ]);
        } catch (\Throwable $e) {
            $this->logger->error('Unexpected error while creating streaming response', [
                'request_id' => $requestId,
                'exception' => $e,
            ]);
            return response()->json(['success' => false], 500);
        }
    }

    /**
     * Handle streaming request with the new architecture.
     *
     * The outer response callback catches anything that escapes this generator,
     * but this method is deliberately defensive: once the HTTP 200 and the SSE
     * headers have been sent, the client must receive a terminal event, never a
     * silently truncated stream.
     */
    private function handleStreamingRequest(
        array $validatedData,
        string $requestId
    ): iterable
    {
        $startedAt = microtime(true);
        $startedAtIso = gmdate('c');
        $firstTokenAt = null;
        $chunkCount = 0;

        $formatError = function (string $errorMessage) use ($requestId): string {
            return $this->formatStreamError($errorMessage, $requestId);
        };

        try {
            $hawki = $this->userRepository->findHawki();
            $avatar_url = $this->avatarStorage->retrieveAvatar($hawki)?->getUrl();
        } catch (\Throwable $e) {
            $this->logger->error('Failed before the SSE header could be sent', [
                'request_id' => $requestId,
                'exception' => $e,
            ]);

            yield $formatError('There was an error while preparing your request. Please try again later.');
            return;
        }

        $this->logger->info('SSE stream started', [
            'request_id' => $requestId,
            'started_at' => $startedAtIso,
            'model' => $validatedData['payload']['model'] ?? 'unknown',
            'user' => $hawki->username,
        ]);

        $formatData = function (
            string|object $content,
            string        $type,
            bool          $isDone = false,
            array|null    $status = null,
            array|null    $additionalData = null
        ) use ($formatError) {
            $messageData = array_merge(
                $additionalData ?? [],
                [
                    'isDone' => $isDone,
                    'content' => $content,
                    'type' => $type,
                    'status' => $status,
                ]
            );

            try {
                return json_encode($messageData, JSON_THROW_ON_ERROR) . "\n";
            } catch (\Throwable $e) {
                $this->logger->error('Error encoding message data to JSON', [
                    'exception' => $e,
                    'messageData' => array_merge(
                        $messageData,
                        ['author' => '**hidden**', 'content' => '**hidden**']
                    )
                ]);

                return $formatError('There was an HAWKI internal issue. Please try again later.');
            }
        };

        $formatStatus = static fn(string $statusKey, mixed $value = '') => $formatData(
            content: '',
            type: 'status',
            isDone: false,
            status: [
                'key' => $statusKey,
                'value' => $value
            ]
        );

        $requestedModelId = (string)($validatedData['payload']['model'] ?? 'unknown');
        $candidates = $this->failoverResolver->candidates($requestedModelId);
        $initialModelId = $candidates[0] ?? $requestedModelId;

        yield $formatData(
            content: '',
            type: 'header',
            isDone: false,
            status: null,
            additionalData: [
                'author' => [
                    'username' => $hawki->username,
                    'name' => $hawki->name,
                    'avatar_url' => $avatar_url,
                ],
                'model' => $initialModelId,
                'requested_model' => $requestedModelId,
                'tools' => $validatedData['payload']['tools'] ?? [],
                'request_id' => $requestId,
            ]
        );

        // Send a small, valid SSE frame immediately after the header. This is
        // deliberately JSON (not an SSE comment) because the legacy frontend
        // parser treats every non-empty line as JSON.
        yield $formatStatus('running');

        $agent = null;
        $lastException = null;
        $lastStreamErrorMessage = null;
        $previousModelId = $initialModelId;
        $succeeded = false;

        foreach ($candidates as $index => $candidate) {
            $lastStreamErrorMessage = null;

            if (connection_aborted()) {
                $this->logger->info('SSE client disconnected before the next model attempt', [
                    'request_id' => $requestId,
                    'model' => $candidate,
                ]);
                return;
            }

            if ($index > 0) {
                $this->logger->warning('AI model failover during SSE stream', [
                    'request_id' => $requestId,
                    'from' => $previousModelId,
                    'to' => $candidate,
                    'requested_model' => $requestedModelId,
                    'exception' => $lastException,
                ]);

                yield $formatData(
                    content: '',
                    type: 'model_failover',
                    isDone: false,
                    status: null,
                    additionalData: [
                        'from' => $previousModelId,
                        'to' => $candidate,
                        'requested_model' => $requestedModelId,
                        'request_id' => $requestId,
                    ]
                );
            }

            $attemptData = $validatedData;
            $attemptData['payload']['model'] = $candidate;

            try {
                $candidateAgent = $this->aiService->getAgent($attemptData);
            } catch (\Throwable $e) {
                $lastException = $e;
                $previousModelId = $candidate;

                if (!$this->failoverPolicy->isRetryable($e)) {
                    break;
                }

                // A model can be unusable for this specific request (for
                // example it does not expose a requested tool). That is not a
                // health problem, so do not open its circuit.
                $this->logger->warning('Could not build AI agent for model candidate', [
                    'request_id' => $requestId,
                    'model' => $candidate,
                    'exception' => $e,
                ]);
                continue;
            }

            $actualModelId = $candidateAgent->getContext()->model->model_id;

            $this->logger->debug('SSE stream upstream connected', [
                'request_id' => $requestId,
                'elapsed_ms' => (int)((microtime(true) - $startedAt) * 1000),
                'model' => $actualModelId,
            ]);

            try {
                $res = $candidateAgent->sendStreaming();
            } catch (\Throwable $e) {
                $lastException = $e;
                $previousModelId = $candidate;

                if (!$this->failoverPolicy->isRetryable($e)) {
                    break;
                }

                $this->recordModelFailure($candidate, $e, $requestId);
                continue;
            }

            $retry = false;
            $outputStarted = false;

            // We batch the citations first, so we can clean them all at once
            // We do this, because we can do multiple URL requests in parallel, which is faster than doing them one by one
            /** @var \Laravel\Ai\Responses\Data\Citation[] $citations */
            $citations = [];

            try {
                foreach ($res as $chunk) {
                    if (connection_aborted()) {
                        $this->logger->info('SSE client disconnected while streaming', [
                            'request_id' => $requestId,
                            'elapsed_ms' => (int)((microtime(true) - $startedAt) * 1000),
                        ]);
                        return;
                    }

                    $chunkCount++;

                    if ($firstTokenAt === null && !($chunk instanceof Citation) && !($chunk instanceof StreamEnd) && !($chunk instanceof Error)) {
                        $firstTokenAt = microtime(true);
                        $this->logger->info('SSE first upstream event received', [
                            'request_id' => $requestId,
                            'elapsed_ms' => (int)(($firstTokenAt - $startedAt) * 1000),
                            'event' => get_class($chunk),
                            'model' => $actualModelId,
                        ]);
                    }

                    if ($chunk instanceof Error) {
                        if (!$outputStarted) {
                            $lastException = new \RuntimeException($chunk->message ?? 'Provider error');
                            $lastStreamErrorMessage = $chunk->message;

                            if ($this->failoverPolicy->isStreamErrorRequestLevel($chunk->type, $chunk->message)) {
                                $this->logger->info('AI model returned a request-level error; not opening its circuit', [
                                    'request_id' => $requestId,
                                    'model' => $candidate,
                                    'error_type' => $chunk->type,
                                    'error' => $chunk->message,
                                ]);
                            } else {
                                $this->recordModelFailure($candidate, $lastException, $requestId);
                            }

                            $this->logger->warning('AI model returned an error before any output; trying the next candidate', [
                                'request_id' => $requestId,
                                'model' => $candidate,
                                'error' => $chunk->message ?? null,
                            ]);
                            $retry = true;
                            $previousModelId = $candidate;
                            break;
                        }

                        $this->logger->error('Error chunk received from agent response', [
                            'request_id' => $requestId,
                            'chunk' => $chunk,
                        ]);
                        yield $formatData(
                            content: $chunk->message ?? '',
                            type: 'error',
                            isDone: true,
                            additionalData: [
                                'request_id' => $requestId,
                                'model' => $actualModelId,
                            ]
                        );
                        return;
                    }

                    if (!$outputStarted && $this->isOutputChunk($chunk)) {
                        $outputStarted = true;
                    }

                    switch (true) {
                        case $chunk instanceof Citation:
                            $citations[] = $chunk->citation;
                            break;
                        case $chunk instanceof TextDelta:
                            yield $formatData(content: $chunk->delta, type: 'message');
                            break;
                        case $chunk instanceof ReasoningStart:
                            yield $formatStatus('reasoning');
                            break;
                        case $chunk instanceof ReasoningDelta:
                            yield $formatStatus('reasoning_delta', $chunk->delta);
                            break;
                        case $chunk instanceof ProviderToolEvent:
                            yield $formatStatus('provider_tool_call', $chunk->type);
                            break;
                        case $chunk instanceof ToolCallEvent:
                            yield $formatStatus('tool_call', $chunk->toolCall->name);
                            break;
                        case $chunk instanceof StreamEnd:
                            foreach ($this->citationCleaner->cleanMany($citations) as $cleanedCitation) {
                                yield $formatData(content: $cleanedCitation, type: 'citation');
                            }
                            yield $formatData(content: '', type: 'message');
                            break;
                    }
                }
            } catch (\Throwable $e) {
                $lastException = $e;
                $previousModelId = $candidate;

                if (!$outputStarted && $this->failoverPolicy->isRetryable($e)) {
                    $this->recordModelFailure($candidate, $e, $requestId);
                    $this->logger->warning('AI model failed before any output; trying the next candidate', [
                        'request_id' => $requestId,
                        'model' => $candidate,
                        'exception' => $e,
                    ]);
                    $retry = true;
                } else {
                    if ($e instanceof RequestException) {
                        $this->logger->error('RequestException while streaming response of agent', [
                            'request_id' => $requestId,
                            'exception' => $e,
                            'response' => $e->response->body(),
                        ]);
                    } else {
                        $this->logger->error('Something went wrong in the stream', [
                            'request_id' => $requestId,
                            'exception' => $e,
                        ]);
                    }

                    yield $formatError('There was an error while sending your request to the AI agent. Please try again later.');
                    return;
                }
            }

            if ($retry) {
                continue;
            }

            $agent = $candidateAgent;
            $this->healthRegistry->recordSuccess($candidate);

            yield $formatData(
                content: $res->text ?? '',
                type: 'completion',
                isDone: true,
                additionalData: [
                    'model' => $actualModelId,
                    'requested_model' => $requestedModelId,
                    'request_id' => $requestId,
                ]
            );

            $succeeded = true;

            $this->logger->info('SSE stream completed', [
                'request_id' => $requestId,
                'elapsed_ms' => (int)((microtime(true) - $startedAt) * 1000),
                'first_event_ms' => $firstTokenAt === null ? null : (int)(($firstTokenAt - $startedAt) * 1000),
                'chunks' => $chunkCount,
                'model' => $actualModelId,
                'requested_model' => $requestedModelId,
            ]);

            break;
        }

        if (!$succeeded) {
            $this->logger->error('All AI model candidates failed for SSE stream', [
                'request_id' => $requestId,
                'requested_model' => $requestedModelId,
                'tried_models' => $candidates,
                'exception' => $lastException,
            ]);

            yield $formatError(
                $lastStreamErrorMessage !== null && $lastStreamErrorMessage !== ''
                    ? $lastStreamErrorMessage
                    : 'There was an error while sending your request to the AI agent. Please try again later.'
            );
            return;
        }

        try {
            if ($agent !== null) {
                $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'private');
            }
        } catch (\Throwable $e) {
            // Usage accounting must never turn a completed stream into a
            // truncated one.
            $this->logger->error('Failed to record usage after SSE stream', [
                'request_id' => $requestId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * JSON error frame that is safe to emit even before the SSE header has
     * been written. It always terminates the stream client-side.
     */
    private function formatStreamError(string $message, string $requestId): string
    {
        try {
            return json_encode([
                    'content' => $message,
                    'type' => 'error',
                    'isDone' => true,
                    'status' => null,
                    'request_id' => $requestId,
                ], JSON_THROW_ON_ERROR) . "\n";
        } catch (\Throwable) {
            return '{"content":"There was an internal error. Please try again later.","type":"error","isDone":true,"status":null}' . "\n";
        }
    }

    /**
     * Sends a non-streaming request and retries with the next failover candidate
     * when a model fails. Only the successful attempt is returned to the caller.
     *
     * @return array{0: AgentInterface, 1: AgentResponse}
     *
     * @throws AllModelCandidatesFailedException when every candidate failed
     */
    private function sendWithFailover(array $validatedData): array
    {
        $requestedModelId = (string)($validatedData['payload']['model'] ?? '');
        $candidates = $this->failoverResolver->candidates($requestedModelId);
        $triedModelIds = [];
        $lastException = null;

        foreach ($candidates as $candidate) {
            $triedModelIds[] = $candidate;
            $attemptData = $validatedData;
            $attemptData['payload']['model'] = $candidate;

            try {
                $agent = $this->aiService->getAgent($attemptData);
            } catch (\Throwable $e) {
                $lastException = $e;

                if (!$this->failoverPolicy->isRetryable($e)) {
                    throw $e;
                }

                $this->logger->warning('Could not build AI agent for model candidate', [
                    'model' => $candidate,
                    'exception' => $e,
                ]);
                continue;
            }

            try {
                $response = $agent->send();
            } catch (\Throwable $e) {
                $lastException = $e;

                if (!$this->failoverPolicy->isRetryable($e)) {
                    throw $e;
                }

                $this->recordModelFailure($candidate, $e, null);
                continue;
            }

            $this->healthRegistry->recordSuccess($candidate);

            if ($candidate !== $requestedModelId) {
                $this->logger->info('AI request failed over to another model', [
                    'requested_model' => $requestedModelId,
                    'model' => $candidate,
                ]);
            }

            return [$agent, $response];
        }

        throw new AllModelCandidatesFailedException($requestedModelId, $triedModelIds, $lastException);
    }

    /**
     * Returns true for stream events that are already visible to the client and
     * therefore make a retry unsafe.
     */
    private function isOutputChunk(object $chunk): bool
    {
        if ($chunk instanceof TextDelta) {
            return '' !== $chunk->delta;
        }

        return $chunk instanceof ReasoningStart
            || $chunk instanceof ReasoningDelta
            || $chunk instanceof ProviderToolEvent
            || $chunk instanceof ToolCallEvent
            || $chunk instanceof ToolResult
            || $chunk instanceof Citation;
    }

    /**
     * Records a failed model attempt. Only model-specific failures affect the
     * circuit breaker; request-shape errors are surfaced immediately.
     */
    private function recordModelFailure(string $modelId, \Throwable $exception, string|null $requestId): void
    {
        if (!$this->failoverPolicy->shouldAffectModelHealth($exception)) {
            return;
        }

        $this->logger->info('AI model attempt failed', [
            'model' => $modelId,
            'request_id' => $requestId,
            'exception_class' => get_class($exception),
        ]);

        $this->healthRegistry->recordFailure($modelId);
    }

    /**
     * Handle a non-streaming request that is not part of a group chat.
     * This is used for the "export" feature, or any other feature that requires a single response from the AI agent without streaming.
     */
    private function handleNonStreamingRequest(array $validatedData): array
    {
        try {
            [$agent, $res] = $this->sendWithFailover($validatedData);
        } catch (AllModelCandidatesFailedException $e) {
            $this->logger->error('All AI models failed for non-streaming request', [
                'exception' => $e,
                'requested_model' => $e->requestedModelId,
                'tried_models' => $e->triedModelIds,
            ]);
            return ['success' => false, 'error' => 'There was an error while sending your request to the AI agent. Please try again later.'];
        } catch (\Throwable $e) {
            $this->logger->error('Unexpected error while sending request to agent', ['exception' => $e]);
            return ['success' => false, 'error' => 'There was an unexpected error while processing your request. Please try again later.'];
        }

        // Record usage
        // The "private" here is crap. Because this may not be a private request, but for example a group chat export.
        // However, I would have to pass a lot of additional data to resolve this properly.
        // For now this is fine and in the future we should generally clean up the token tracking.
        $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'private');

        try {
            return [
                'success' => true,
                'content' => json_encode(['text' => $res->text], JSON_THROW_ON_ERROR),
                'model' => $agent->getContext()->model->model_id,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Error encoding message data to JSON', [
                'exception' => $e
            ]);

            return ['success' => false, 'error' => 'There was an error while processing the AI agent response. Please try again later.'];
        }
    }

    /**
     * Handle group chat requests with the new architecture
     */
    private function handleGroupChatRequest(array $validatedData): void
    {
        $isUpdate = (bool)($validatedData['isUpdate'] ?? false);

        // @todo use a repository
        $room = Room::where('slug', $validatedData['slug'])->firstOrFail();

        $requestedModelId = (string)$validatedData['payload']['model'];

        try {
            // Broadcast initial generation status
            $generationStatus = [
                'type' => 'status',
                'data' => [
                    'slug' => $room->slug,
                    'isGenerating' => true,
                    'model' => $requestedModelId
                ]
            ];

            broadcast(new RoomMessageEvent($generationStatus));

            // We set this to true, to tell the request factory to look for the group chat context and not the private context.
            // Ugly as sin, and a real hack, but just a temporary construct until 2.6.0, so go and judge me!
            $validatedData['payload']['broadcast'] = true;
            [$agent, $res] = $this->sendWithFailover($validatedData);

            $actualModel = $agent->getContext()->model;

            if ($actualModel->model_id !== $requestedModelId) {
                $this->logger->info('AI group chat request failed over to another model', [
                    'requested_model' => $requestedModelId,
                    'model' => $actualModel->model_id,
                    'room_slug' => $room->slug,
                ]);
            }

            $this->usageAnalyzer->submitUsageRecord($agent->getUsage(), 'group');

            $text = $res->text;

            $citations = $this->citationCleaner->cleanMany($res->meta->citations->all());
        } catch (\Throwable $e) {
            $this->logger->error('Error handling group chat request', [
                'exception' => $e,
                'room_slug' => $room->slug,
            ]);

            broadcast(new RoomMessageEvent([
                'type' => 'status',
                'data' => [
                    'slug' => $room->slug,
                    'isGenerating' => false,
                    'error' => 'Failed to generate response. Please try again later.',
                    'model' => $validatedData['payload']['model']
                ]
            ]));

            return;
        }

        $content = [
            'text' => $text
        ];

        if (!empty($citations)) {
            $content['citations'] = array_map(static function (\Laravel\Ai\Responses\Data\Citation $citation): array {
                if ($citation instanceof Arrayable) {
                    return $citation->toArray();
                }
                return [
                    'title' => $citation->title ?? '',
                ];
            }, $citations);
        }

        $encryptedData = (new SymmetricCrypto())->encrypt(
            json_encode($content, JSON_THROW_ON_ERROR),
            base64_decode($validatedData['key'])
        );

        // Store message
        $member = $room->members()->where('user_id', 1)->firstOrFail();
        if ($isUpdate) {
            $message = $this->groupMessageHandler->update($room, [
                'message_id' => $validatedData['messageId'],
                'model' => $actualModel->model_id,
                'content' => [
                    'text' => [
                        'ciphertext' => base64_encode($encryptedData->ciphertext),
                        'iv' => base64_encode($encryptedData->iv),
                        'tag' => base64_encode($encryptedData->tag),
                    ]
                ],
                'metadata' => [
                    'tools' => $validatedData['payload']['tools'] ?? null,
                    'params' => $validatedData['payload']['params'] ?? null,
                ],
            ]);
        } else {
            $message = $this->groupMessageHandler->create(
                $room,
                [
                    'threadId' => $validatedData['threadIndex'],
                    'member' => $member,
                    'message_role' => 'assistant',
                    'model' => $actualModel->model_id,
                    'content' => [
                        'text' => [
                            'ciphertext' => base64_encode($encryptedData->ciphertext),
                            'iv' => base64_encode($encryptedData->iv),
                            'tag' => base64_encode($encryptedData->tag),
                        ]
                    ],
                    'metadata' => [
                        'tools' => $validatedData['payload']['tools'] ?? null,
                        'params' => $validatedData['payload']['params'] ?? null,
                    ],
                ],
                $member->user
            );
        }

        $broadcastObject = [
            'slug' => $room->slug,
            'message_id' => $message->message_id,
        ];

        SendMessage::dispatch($broadcastObject, $isUpdate)->onQueue('message_broadcast');

        RoomAiWritingEndedEvent::dispatch($room, $actualModel);

        // Update and broadcast final generation status. Keep the requested
        // model in the typing status so the room clears the same entry it
        // created, and tell clients when a fallback produced the answer.
        broadcast(new RoomMessageEvent([
            'type' => 'status',
            'data' => [
                'slug' => $room->slug,
                'isGenerating' => false,
                'model' => $requestedModelId,
                'modelFailover' => $actualModel->model_id !== $requestedModelId
                    ? ['from' => $requestedModelId, 'to' => $actualModel->model_id]
                    : null,
            ]
        ]));
    }
}

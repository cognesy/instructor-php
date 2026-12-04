<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Embeddings;

use Cognesy\Polyglot\Embeddings\Config\EmbeddingsRetryPolicy;
use Cognesy\Polyglot\Embeddings\Contracts\CanHandleVectorization;
use Cognesy\Polyglot\Embeddings\Data\EmbeddingsRequest;
use Cognesy\Polyglot\Embeddings\Data\EmbeddingsResponse;
use Cognesy\Polyglot\Embeddings\Events\EmbeddingsResponseReceived;
use Cognesy\Polyglot\Support\Retry\CanDelayRetries;
use Cognesy\Polyglot\Support\Retry\SystemRetryDelay;
use Psr\EventDispatcher\EventDispatcherInterface;

class PendingEmbeddings
{
    private readonly CanHandleVectorization $driver;

    private readonly EventDispatcherInterface $events;

    private readonly EmbeddingsRequest $request;

    private ?EmbeddingsResponse $response = null;

    private readonly CanDelayRetries $retryDelay;

    public function __construct(
        EmbeddingsRequest $request,
        CanHandleVectorization $driver,
        EventDispatcherInterface $events,
        ?CanDelayRetries $retryDelay = null,
    ) {
        $this->retryDelay = $retryDelay ?? new SystemRetryDelay;
        $this->events = $events;
        $this->request = $request;
        $this->driver = $driver;
    }

    public function request(): EmbeddingsRequest
    {
        return $this->request;
    }

    public function get(): EmbeddingsResponse
    {
        if ($this->response === null) {
            $this->response = $this->makeResponse();
        }

        return $this->response;
    }

    private function makeResponse(): EmbeddingsResponse
    {
        $policy = $this->request->retryPolicy() ?? new EmbeddingsRetryPolicy;
        $maxAttempts = max(1, $policy->maxAttempts);
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = $this->driver->handle($this->request);
                $this->events->dispatch(new EmbeddingsResponseReceived($this->responseEventData($response)));

                return $response;
            } catch (\Throwable $e) {
                $shouldRetry = $attempt < $maxAttempts
                    && $policy->shouldRetryException($e, $attempt);
                if (! $shouldRetry) {
                    throw $e;
                }
                $delayMs = $policy->delayMsForAttempt($attempt);
                if ($delayMs > 0) {
                    $this->retryDelay->delay($delayMs);
                }
            }
        }
    }

    private function responseEventData(EmbeddingsResponse $response): array
    {
        $firstVector = $response->first();

        return [
            'model' => $this->request->model(),
            ...$this->modelMetadata(),
            'inputCount' => count($this->request->inputs()),
            'vectorCount' => count($response->vectors()),
            'dimensions' => $firstVector === null ? 0 : count($firstVector->values()),
            'usage' => $response->usage()->toArray(),
        ];
    }

    /** @return array<string, string> */
    private function modelMetadata(): array
    {
        $profile = $this->request->modelProfile();
        if ($profile === null) {
            return [];
        }

        return [
            'modelKey' => $profile->driver.'/'.$profile->model,
            'modelCatalogVersion' => $profile->catalogVersion,
        ];
    }
}

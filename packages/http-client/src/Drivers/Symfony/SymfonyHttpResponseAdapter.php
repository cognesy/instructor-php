<?php declare(strict_types=1);

namespace Cognesy\Http\Drivers\Symfony;

use Cognesy\Events\Support\ListenerGate;
use Cognesy\Http\Contracts\CanAdaptHttpResponse;
use Cognesy\Http\Data\HttpResponse;
use Cognesy\Http\Events\HttpResponseChunkReceived;
use Cognesy\Http\Events\HttpStreamCompleted;
use Psr\EventDispatcher\EventDispatcherInterface;
use Cognesy\Http\Stream\IterableStream;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Class SymfonyHttpResponse
 *
 * Implements HttpResponse contract for Symfony HTTP client
 */
class SymfonyHttpResponseAdapter implements CanAdaptHttpResponse
{
    private ResponseInterface $response;
    private HttpClientInterface $client;
    private EventDispatcherInterface $events;
    private bool $isStreamed;

    public function __construct(
        HttpClientInterface $client,
        ResponseInterface $response,
        EventDispatcherInterface $events,
        bool $isStreamed,
        private readonly string $requestId,
        private float $connectTimeout = 1,
    ) {
        $this->client = $client;
        $this->response = $response;
        $this->events = $events;
        $this->isStreamed = $isStreamed;
    }

    #[\Override]
    public function toHttpResponse() : HttpResponse {
        if ($this->isStreamed) {
            return HttpResponse::streaming(
                statusCode: $this->response->getStatusCode(),
                headers: $this->response->getHeaders(false),
                stream: new IterableStream($this->stream()),
            );
        }
        return HttpResponse::sync(
            statusCode: $this->response->getStatusCode(),
            headers: $this->response->getHeaders(false),
            body: $this->body(),
        );
    }

    // INTERNAL //////////////////////////////////////////////////////////////////////////

    private function body(): string {
        // workaround to handle connect timeout: https://github.com/symfony/symfony/pull/57811
        /** @noinspection LoopWhichDoesNotLoopInspection */
        foreach ($this->client->stream($this->response, $this->connectTimeout) as $chunk) {
            if ($chunk->isTimeout() && !$this->response->getInfo('connect_time')) {
                $this->response->cancel();
                throw new TimeoutException('Connect timeout');
            }
            break;
        }
        return $this->response->getContent(false); // false = don't throw on error codes
    }

    private function stream(): \Generator {
        $bytes = 0;
        $chunkCount = 0;
        $outcome = 'abandoned';
        $error = null;
        $emitChunkEvents = ListenerGate::wants($this->events, HttpResponseChunkReceived::class);
        try {
            foreach ($this->client->stream($this->response) as $chunk) {
                $chunk = $chunk->getContent();
                $bytes += strlen($chunk);
                $chunkCount++;
                if ($emitChunkEvents) {
                    $this->events->dispatch(new HttpResponseChunkReceived([
                        'requestId' => $this->requestId,
                        'chunk' => $chunk,
                    ]));
                }
                yield $chunk;
            }
            $outcome = 'completed';
        } catch (\Throwable $error) {
            $outcome = 'failed';
            throw $error;
        } finally {
            if ($outcome !== 'completed') {
                $this->response->cancel();
            }
            $payload = [
                'requestId' => $this->requestId,
                'outcome' => $outcome,
                'bytes' => $bytes,
                'chunks' => $chunkCount,
            ];
            $payload = match (true) {
                $error !== null => [...$payload, 'error' => $error->getMessage()],
                default => $payload,
            };

            $this->events->dispatch(new HttpStreamCompleted($payload));
        }
    }
}

<?php declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Exceptions\TimeoutException;
use Cognesy\Polyglot\Embeddings\Config\EmbeddingsRetryPolicy;
use Cognesy\Polyglot\Embeddings\Data\EmbeddingsRequest;
use Cognesy\Polyglot\Embeddings\Data\EmbeddingsResponse;
use Cognesy\Polyglot\Embeddings\EmbeddingsRuntime;
use Cognesy\Polyglot\Support\Retry\CanDelayRetries;
use Cognesy\Polyglot\Tests\Support\FakeEmbeddingsDriver;

it('lets sibling embeddings progress during retry backoff', function (bool $cancel) {
    $delay = new class implements CanDelayRetries {
        public array $calls = [];
        public function delay(int $milliseconds): void {
            $this->calls[] = $milliseconds;
            Fiber::suspend('backoff');
        }
    };
    $driver = new FakeEmbeddingsDriver(onResponse: function (EmbeddingsRequest $request, FakeEmbeddingsDriver $driver): EmbeddingsResponse {
        if (in_array($driver->handleCalls, [1, 4], true)) {
            throw new TimeoutException('retry');
        }
        return new EmbeddingsResponse();
    });
    $runtime = new EmbeddingsRuntime($driver, new EventDispatcher());
    $cooperative = $runtime->withRetryDelay($delay);
    $request = new EmbeddingsRequest(input: ['hello'], retryPolicy: new EmbeddingsRetryPolicy(
        maxAttempts: 2, baseDelayMs: 10, jitter: 'none',
    ));
    $pending = $cooperative->create($request);
    $retrying = new Fiber(fn() => $pending->get());
    expect($retrying->start())->toBe('backoff');
    $sibling = new Fiber(fn() => $runtime->create($request)->get());
    $sibling->start();
    expect($sibling->getReturn())->toBeInstanceOf(EmbeddingsResponse::class)
        ->and($retrying->isSuspended())->toBeTrue()->and($delay->calls)->toBe([10]);
    if ($cancel) {
        $error = new RuntimeException('cancelled');
        expect(fn() => $retrying->throw($error))->toThrow($error);
        expect($driver->handleCalls)->toBe(2);
        return;
    }
    $retrying->resume();
    expect($pending->get())->toBe($retrying->getReturn())->and($driver->handleCalls)->toBe(3);
    expect($runtime->create($request)->get())->toBeInstanceOf(EmbeddingsResponse::class)
        ->and($driver->handleCalls)->toBe(5)->and($delay->calls)->toBe([10]);
})->with(['retry' => false, 'cancel' => true]);

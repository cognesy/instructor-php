<?php

declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Exceptions\TimeoutException;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Config\InferenceRetryPolicy;
use Cognesy\Polyglot\Inference\Creation\InferenceRequestBuilder;
use Cognesy\Polyglot\Inference\Data\AssistantMessageChunks;
use Cognesy\Polyglot\Inference\Data\PartialInferenceDelta;
use Cognesy\Polyglot\Inference\InferenceRuntime;
use Cognesy\Polyglot\Support\Retry\CanDelayRetries;
use Cognesy\Polyglot\Tests\Support\FakeInferenceDriver;

it('lets another streamed inference finish while a retry is suspended', function () {
    $delay = new class implements CanDelayRetries {
        public array $milliseconds = [];

        public function delay(int $milliseconds): void {
            $this->milliseconds[] = $milliseconds;
            Fiber::suspend('backoff');
        }
    };
    $driver = new FakeInferenceDriver(onStream: function ($request, FakeInferenceDriver $driver): iterable {
        if (in_array($driver->streamCalls, [1, 4], true)) {
            throw new TimeoutException('retry this request');
        }
        yield new PartialInferenceDelta(
            messageChunks: AssistantMessageChunks::empty()->withTextDelta('text:0', 'done'),
            finishReason: 'stop',
        );
    });
    $runtime = new InferenceRuntime($driver, new EventDispatcher());
    $cooperative = $runtime->withRetryDelay($delay);
    $request = (new InferenceRequestBuilder())
        ->withMessages(Messages::fromString('test'))
        ->withStreaming(true)
        ->withRetryPolicy(new InferenceRetryPolicy(maxAttempts: 2, baseDelayMs: 10, jitter: 'none'))
        ->create();
    $retrying = new Fiber(fn() => $cooperative->create($request)->response()->message()->content()->toString());

    expect($retrying->start())->toBe('backoff');
    $sibling = new Fiber(fn() => $runtime->create($request)->response()->message()->content()->toString());
    $sibling->start();
    expect($sibling->getReturn())->toBe('done')
        ->and($retrying->isSuspended())->toBeTrue();
    $retrying->resume();

    expect($retrying->getReturn())->toBe('done')
        ->and($driver->streamCalls)->toBe(3)
        ->and($delay->milliseconds)->toBe([10])
        ->and($cooperative)->not->toBe($runtime);

    // The original runtime still uses its synchronous default, even after cloning.
    expect($runtime->create($request)->response()->message()->content()->toString())->toBe('done')
        ->and($driver->streamCalls)->toBe(5)
        ->and($delay->milliseconds)->toBe([10]);
});


it('does not call the delay implementation when retry backoff is zero', function () {
    $delay = new class implements CanDelayRetries {
        public function delay(int $milliseconds): void {
            throw new LogicException('zero backoff must not suspend');
        }
    };
    $retry = new \Cognesy\Polyglot\Inference\Core\InferenceRetryLoop(
        new InferenceRetryPolicy(baseDelayMs: 0), $delay,
    );
    $retry->awaitRetryDelay(1);
    expect(true)->toBeTrue();
});

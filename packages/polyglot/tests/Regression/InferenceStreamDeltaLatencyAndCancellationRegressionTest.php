<?php declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Cancellation\InferenceCancellationToken;
use Cognesy\Polyglot\Inference\Config\InferenceRetryPolicy;
use Cognesy\Polyglot\Inference\Data\AssistantMessageChunks;
use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\PartialInferenceDelta;
use Cognesy\Polyglot\Inference\Events\PartialInferenceDeltaCreated;
use Cognesy\Polyglot\Inference\Exceptions\InferenceCancelledException;
use Cognesy\Polyglot\Inference\InferenceRuntime;
use Cognesy\Polyglot\Tests\Support\FakeInferenceDriver;

/**
 * Streaming latency and control regressions:
 * - a visible delta is published before the driver is asked for the next chunk
 *   (previously every delta waited for the following provider event);
 * - tool-call argument fragments are carried on PartialInferenceDeltaCreated;
 * - a cancellation token stops a stream between deltas, releases the driver stream,
 *   and is never retried.
 */

function latencyTextDelta(string $text, ?string $finishReason = null): PartialInferenceDelta {
    return new PartialInferenceDelta(
        messageChunks: AssistantMessageChunks::empty()->withTextDelta('t:0', $text),
        finishReason: $finishReason ?? '',
        usage: new InferenceUsage(outputTokens: 1),
    );
}

function latencyStreamRequest(?InferenceRetryPolicy $retry = null): InferenceRequest {
    return new InferenceRequest(
        messages: Messages::fromString('hello'),
        model: 'fake-model',
        options: ['stream' => true],
        retryPolicy: $retry,
    );
}

it('publishes each delta before pulling the next chunk from the driver', function () {
    $log = [];
    $events = new EventDispatcher();
    $events->addListener(PartialInferenceDeltaCreated::class, function (PartialInferenceDeltaCreated $e) use (&$log): void {
        $log[] = 'event:' . $e->data['contentDelta'];
    });
    $driver = new FakeInferenceDriver(onStream: function () use (&$log): iterable {
        $log[] = 'driver:A';
        yield latencyTextDelta('A');
        $log[] = 'driver:B';
        yield latencyTextDelta('B');
        $log[] = 'driver:C';
        yield latencyTextDelta('C', 'stop');
    });
    $runtime = new InferenceRuntime(driver: $driver, events: $events);

    foreach ($runtime->create(latencyStreamRequest())->stream()->deltas() as $_) {
    }

    expect($log)->toBe(['driver:A', 'event:A', 'driver:B', 'event:B', 'driver:C', 'event:C']);
});

it('yields a delta to the consumer before pulling the next chunk', function () {
    $log = [];
    $driver = new FakeInferenceDriver(onStream: function () use (&$log): iterable {
        $log[] = 'driver:A';
        yield latencyTextDelta('A');
        $log[] = 'driver:B';
        yield latencyTextDelta('B', 'stop');
    });
    $runtime = new InferenceRuntime(driver: $driver, events: new EventDispatcher());

    foreach ($runtime->create(latencyStreamRequest())->stream()->deltas() as $delta) {
        $log[] = 'consumer:' . $delta->messageChunks->textDelta();
    }

    expect($log)->toBe(['driver:A', 'consumer:A', 'driver:B', 'consumer:B']);
});

it('carries tool-call argument fragments on the delta event', function () {
    $captured = [];
    $events = new EventDispatcher();
    $events->addListener(PartialInferenceDeltaCreated::class, function (PartialInferenceDeltaCreated $e) use (&$captured): void {
        $captured[] = $e->data['toolCallDeltas'];
    });
    $driver = new FakeInferenceDriver(streamBatches: [[
        new PartialInferenceDelta(messageChunks: AssistantMessageChunks::empty()->withToolCallDelta('tc:0', 'call_1', 'search', '{"q":')),
        new PartialInferenceDelta(messageChunks: AssistantMessageChunks::empty()->withToolCallDelta('tc:0', arguments: '"php"}')),
        new PartialInferenceDelta(finishReason: 'tool_calls'),
    ]]);
    $runtime = new InferenceRuntime(driver: $driver, events: $events);

    $runtime->create(latencyStreamRequest())->response();

    expect($captured[0])->toBe([['index' => 'tc:0', 'id' => 'call_1', 'name' => 'search', 'argumentsDelta' => '{"q":']])
        ->and($captured[1])->toBe([['index' => 'tc:0', 'id' => '', 'name' => '', 'argumentsDelta' => '"php"}']]);
});

it('reports no tool-call deltas for text-only deltas', function () {
    $captured = [];
    $events = new EventDispatcher();
    $events->addListener(PartialInferenceDeltaCreated::class, function (PartialInferenceDeltaCreated $e) use (&$captured): void {
        $captured[] = $e->data['toolCallDeltas'];
    });
    $runtime = new InferenceRuntime(
        driver: new FakeInferenceDriver(streamBatches: [[latencyTextDelta('hi', 'stop')]]),
        events: $events,
    );

    $runtime->create(latencyStreamRequest())->response();

    expect($captured)->toBe([[]]);
});

it('stops a stream between deltas, releases the driver stream and does not retry', function () {
    $token = new InferenceCancellationToken();
    $released = false;
    $pulled = 0;
    $driver = new FakeInferenceDriver(onStream: function () use (&$released, &$pulled): iterable {
        try {
            foreach (['A', 'B', 'C'] as $text) {
                $pulled++;
                yield latencyTextDelta($text);
            }
        } finally {
            $released = true;
        }
    });
    $runtime = (new InferenceRuntime(driver: $driver, events: new EventDispatcher()))->withCancellation($token);
    $seen = [];
    $error = null;

    try {
        foreach ($runtime->create(latencyStreamRequest(new InferenceRetryPolicy(maxAttempts: 3)))->stream()->deltas() as $delta) {
            $seen[] = $delta->messageChunks->textDelta();
            $token->cancel('user stop');
        }
    } catch (InferenceCancelledException $e) {
        $error = $e;
    }
    gc_collect_cycles();

    expect($seen)->toBe(['A'])
        ->and($error)->toBeInstanceOf(InferenceCancelledException::class)
        ->and($error?->reason)->toBe('user stop')
        ->and($pulled)->toBe(1)
        ->and($released)->toBeTrue()
        ->and($driver->streamCalls)->toBe(1);
});

it('does not send a request when cancelled beforehand', function () {
    $token = new InferenceCancellationToken();
    $token->cancel('too late');
    $driver = new FakeInferenceDriver();
    $runtime = (new InferenceRuntime(driver: $driver, events: new EventDispatcher()))->withCancellation($token);

    $nonStreamed = new InferenceRequest(messages: Messages::fromString('hi'), model: 'fake-model', retryPolicy: new InferenceRetryPolicy(maxAttempts: 3));

    expect(fn() => $runtime->create($nonStreamed)->response())->toThrow(InferenceCancelledException::class)
        ->and(fn() => $runtime->create(latencyStreamRequest())->response())->toThrow(InferenceCancelledException::class)
        ->and($driver->responseCalls)->toBe(0)
        ->and($driver->streamCalls)->toBe(0);
});

it('leaves the original runtime uncancellable', function () {
    $token = new InferenceCancellationToken();
    $token->cancel();
    $runtime = new InferenceRuntime(
        driver: new FakeInferenceDriver(streamBatches: [[latencyTextDelta('ok', 'stop')]]),
        events: new EventDispatcher(),
    );
    $runtime->withCancellation($token);

    expect($runtime->create(latencyStreamRequest())->response()->message()->toString())->toBe('ok');
});

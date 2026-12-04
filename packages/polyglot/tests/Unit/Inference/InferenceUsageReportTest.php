<?php declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Exceptions\TimeoutException;
use Cognesy\Messages\Message;
use Cognesy\Polyglot\Inference\Config\InferenceRetryPolicy;
use Cognesy\Polyglot\Inference\Data\{InferenceExecution,InferenceRequest,InferenceResponse,PartialInferenceDelta};
use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIUsageFormat;
use Cognesy\Polyglot\Inference\PendingInference;
use Cognesy\Polyglot\Tests\Support\FakeInferenceDriver;

it('reports both length-recovery attempts while response exposes only the last usage', function () {
    $usage = (new OpenAIUsageFormat())->fromData(['usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]]);
    $driver = new FakeInferenceDriver(responses: [
        new InferenceResponse(message: Message::asAssistant('partial'), finishReason: 'length', usage: $usage),
        new InferenceResponse(message: Message::asAssistant('done'), finishReason: 'stop', usage: $usage),
    ]);
    $pending = new PendingInference(InferenceExecution::fromRequest(new InferenceRequest(
        retryPolicy: new InferenceRetryPolicy(maxAttempts: 1, baseDelayMs: 0, lengthRecovery: 'continue', lengthMaxAttempts: 2),
    )), $driver, new EventDispatcher());
    $before = $pending->usageReport();
    $response = $pending->response();
    $report = $pending->usageReport();
    expect($before->startedAttempts)->toBe(0)
        ->and($before->finalized)->toBeFalse()
        ->and($response->usage()->observation()->toArray())->toBe(['inputTokens' => 7, 'outputTokens' => 3])
        ->and($report->startedAttempts)->toBe(2)
        ->and($report->completedResponses)->toBe(2)
        ->and($report->finalized)->toBeTrue()
        ->and($report->observation->toArray())->toBe(['inputTokens' => 14, 'outputTokens' => 6])
        ->and($driver->responseCalls)->toBe(2)
        ->and($before->observation->toArray())->toBe([]);
});

it('does not present a timeout then success as completely observed usage', function () {
    $driver = new FakeInferenceDriver(onResponse: function ($request, FakeInferenceDriver $driver) {
        if ($driver->responseCalls === 1) { throw new TimeoutException('secret diagnostic'); }
        return new InferenceResponse(finishReason: 'stop', usage: (new OpenAIUsageFormat())->fromData([
            'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3],
        ]));
    });
    $pending = new PendingInference(InferenceExecution::fromRequest(new InferenceRequest(
        retryPolicy: new InferenceRetryPolicy(maxAttempts: 2, baseDelayMs: 0),
    )), $driver, new EventDispatcher());
    $pending->response();
    $report = $pending->usageReport();
    expect($report->startedAttempts)->toBe(2)
        ->and($report->completedResponses)->toBe(1)
        ->and($report->observation->toArray())->toBe([])
        ->and($report->finalized)->toBeTrue()
        ->and(array_keys(get_object_vars($report)))->toBe(['startedAttempts', 'completedResponses', 'finalized', 'observation']);
});

it('does not count an interrupted stream snapshot as a complete response', function () {
    $driver = new FakeInferenceDriver(onStream: function () {
        yield new PartialInferenceDelta(usage: (new OpenAIUsageFormat())->fromData(['usage' => ['prompt_tokens' => 7, 'completion_tokens' => 0]]));
        throw new RuntimeException('dropped stream');
    });
    $pending = new PendingInference(InferenceExecution::fromRequest(new InferenceRequest(options: ['stream' => true])),
        $driver, new EventDispatcher());
    expect(fn() => iterator_to_array($pending->stream()->deltas()))->toThrow(RuntimeException::class, 'dropped stream');
    $report = $pending->usageReport();
    expect($report->startedAttempts)->toBe(1)
        ->and($report->completedResponses)->toBe(0)
        ->and($report->observation->toArray())->toBe([]);
});

it('keeps observations through the finalized attempt-list aggregate', function () {
    $usage = (new OpenAIUsageFormat())->fromData(['usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]]);
    $execution = InferenceExecution::empty()->withSuccessfulAttempt(new InferenceResponse(usage: $usage))
        ->withSuccessfulAttempt(new InferenceResponse(usage: $usage));
    expect($execution->usage()->observation()->toArray())->toBe(['inputTokens' => 14, 'outputTokens' => 6]);
});

it('preserves current-attempt observations when no finalized attempts exist', function () {
    $usage = (new OpenAIUsageFormat())->fromData(['usage' => ['prompt_tokens' => 7]]);
    $execution = new InferenceExecution(currentAttempt: new \Cognesy\Polyglot\Inference\Data\InferenceAttempt(
        usage: $usage, isFinalized: false,
    ));
    expect($execution->usage()->observation()->toArray())->toBe(['inputTokens' => 7]);
});

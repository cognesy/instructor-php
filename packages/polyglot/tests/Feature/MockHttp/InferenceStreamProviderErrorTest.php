<?php

declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Data\HttpResponse;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Http\Drivers\Mock\MockHttpResponseFactory;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Config\InferenceRetryPolicy;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Events\InferenceAttemptFailed;
use Cognesy\Polyglot\Inference\Events\InferenceCompleted;
use Cognesy\Polyglot\Inference\Exceptions\ProviderTransientException;
use Cognesy\Polyglot\Inference\Inference;
use Cognesy\Polyglot\Inference\InferenceRuntime;

/**
 * A provider that fails after it started streaming cannot change the HTTP status, so it reports
 * the failure as an event inside the stream. That event must reach the caller as an exception;
 * otherwise a truncated answer is indistinguishable from a complete one.
 */
function streamErrorInference(MockHttpDriver $mock, string $driver, ?EventDispatcher $events = null): Inference
{
    return Inference::fromRuntime(InferenceRuntime::fromConfig(
        config: new LLMConfig(apiUrl: 'https://provider.test/v1', apiKey: 'k', endpoint: '/e', model: 'm', driver: $driver),
        events: $events ?? new EventDispatcher,
        httpClient: (new HttpClientBuilder)->withDriver($mock)->create(),
    ))->withMessages(Messages::fromString('Hi'))->withStreaming(true);
}

function streamErrorCases(): array
{
    $path = __DIR__.'/../../Fixtures/stream-provider-errors.json';
    $cases = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    return array_map(static fn (array $case): array => [$case], $cases);
}

it('raises the provider error after delivering the text received so far', function (array $case) {
    $mock = new MockHttpDriver;
    $mock->on()->post(null)->replySSEFromJson($case['events'], addDone: false);
    $events = new EventDispatcher;
    $failedAttempts = [];
    $completions = [];
    $events->addListener(InferenceAttemptFailed::class, function (InferenceAttemptFailed $event) use (&$failedAttempts): void {
        $failedAttempts[] = $event;
    });
    $events->addListener(InferenceCompleted::class, function (InferenceCompleted $event) use (&$completions): void {
        $completions[] = $event->isSuccess();
    });
    $text = '';
    $error = null;

    try {
        foreach (streamErrorInference($mock, $case['driver'], $events)->stream()->deltas() as $delta) {
            $text .= $delta->messageChunks->textDelta();
        }
    } catch (RuntimeException $caught) {
        $error = $caught;
    }

    expect($text)->toBe('Half')
        ->and($error)->not->toBeNull()
        ->and((new ReflectionClass($error))->getShortName())->toBe($case['exception'])
        ->and($error->getMessage())->toBe($case['message'])
        ->and($error->statusCode ?? null)->toBe($case['statusCode'])
        ->and($failedAttempts)->toHaveCount(1)
        ->and($completions)->toBe([false]);
})->with(streamErrorCases());

it('raises the provider error from final() and response() too', function (string $method) {
    $case = streamErrorCases()['openai: typed error object'][0];
    $mock = new MockHttpDriver;
    $mock->on()->post(null)->replySSEFromJson($case['events'], addDone: false);
    $inference = streamErrorInference($mock, 'openai');

    match ($method) {
        'final' => $inference->stream()->final(),
        'response' => $inference->response(),
    };
})->with(['final', 'response'])->throws(ProviderTransientException::class, 'The model stopped.');

it('retries a transient provider error when the retry policy allows it', function () {
    $case = streamErrorCases()['openai: typed error object'][0];
    $sse = static fn (array $events): string => implode('', array_map(
        static fn (array $event): string => 'data: '.json_encode($event, JSON_THROW_ON_ERROR)."\n\n",
        $events,
    ));
    $complete = [['choices' => [['index' => 0, 'delta' => ['content' => 'Whole answer'], 'finish_reason' => 'stop']]]];
    $bodies = [$sse($case['events']), $sse($complete)];
    $calls = 0;
    $mock = new MockHttpDriver;
    $mock->on()->post(null)->reply(function () use (&$calls, $bodies): HttpResponse {
        return MockHttpResponseFactory::streaming(200, ['content-type' => 'text/event-stream'], [$bodies[$calls++]]);
    });

    $response = streamErrorInference($mock, 'openai')
        ->withRetryPolicy(new InferenceRetryPolicy(maxAttempts: 2, baseDelayMs: 0, maxDelayMs: 0, jitter: 'none'))
        ->response();

    expect($calls)->toBe(2)
        ->and($response->message()->content()->toString())->toBe('Whole answer');
});

it('does not mistake empty error fields for a failure', function (mixed $empty) {
    $mock = new MockHttpDriver;
    $mock->on()->post(null)->replySSEFromJson([
        ['error' => $empty, 'choices' => [['index' => 0, 'delta' => ['content' => 'Whole'], 'finish_reason' => null]]],
        ['error' => $empty, 'choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']]],
    ]);

    $response = streamErrorInference($mock, 'openai')->response();

    expect($response->message()->content()->toString())->toBe('Whole')
        ->and($response->finishReason()->value)->toBe('stop');
})->with([null, '', [[]], false]);

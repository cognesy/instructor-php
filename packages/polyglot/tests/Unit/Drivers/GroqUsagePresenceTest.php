<?php declare(strict_types=1);

use Cognesy\Http\Data\HttpResponse;
use Cognesy\Polyglot\BatchInference\Results\FileBatchRecordDecoder;
use Cognesy\Polyglot\Inference\Drivers\Groq\{GroqResponseAdapter, GroqUsageFormat};
use Cognesy\Polyglot\Inference\Streaming\InferenceStreamState;

it('preserves nested Groq usage through response, stream and batch decoding', function (int $tokens) {
    $payload = [
        'choices' => [['message' => ['content' => 'answer'], 'delta' => ['content' => 'answer'], 'finish_reason' => 'stop']],
        'x_groq' => ['usage' => ['prompt_tokens' => $tokens, 'completion_tokens' => $tokens]],
    ];
    $adapter = new GroqResponseAdapter(new GroqUsageFormat());
    $response = $adapter->fromResponse(HttpResponse::sync(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));
    $state = new InferenceStreamState();
    foreach ($adapter->fromStreamDeltas([json_encode($payload, JSON_THROW_ON_ERROR)]) as $delta) {
        $state->applyDelta($delta);
    }
    $batch = (new FileBatchRecordDecoder('groq-chat'))->decode([
        'custom_id' => 'fixture', 'response' => ['status_code' => 200, 'body' => $payload],
    ], 'artifact');
    foreach ([$response, $state->finalResponse(), $batch->result()->unwrap()] as $observed) {
        expect($observed->hasUsage())->toBeTrue()
            ->and($observed->usage()->inputTokens)->toBe($tokens)
            ->and($observed->usage()->outputTokens)->toBe($tokens);
    }
})->with([0, 7]);

it('keeps quiet Groq response usage absent', function () {
    $adapter = new GroqResponseAdapter(new GroqUsageFormat());
    $response = $adapter->fromResponse(HttpResponse::sync(200, [], '{"choices":[]}'));
    expect($response->hasUsage())->toBeFalse();
});

it('wires the nested usage adapter in the default Groq registry', function () {
    $mock = new \Cognesy\Http\Drivers\Mock\MockHttpDriver();
    $mock->addResponse(\Cognesy\Http\Drivers\Mock\MockHttpResponseFactory::success(body: json_encode([
        'choices' => [['message' => ['content' => 'answer'], 'finish_reason' => 'stop']],
        'x_groq' => ['usage' => ['prompt_tokens' => 11, 'completion_tokens' => 22]],
    ], JSON_THROW_ON_ERROR)));
    $config = new \Cognesy\Polyglot\Inference\Config\LLMConfig(
        apiUrl: 'https://fixture.invalid', apiKey: 'fixture', endpoint: '/chat/completions', model: 'fixture', driver: 'groq',
    );
    $driver = \Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry::default()->makeDriver(
        'groq', $config, (new \Cognesy\Http\Creation\HttpClientBuilder())->withDriver($mock)->create(),
        new \Cognesy\Events\Dispatchers\EventDispatcher(),
    );
    $response = $driver->makeResponseFor(new \Cognesy\Polyglot\Inference\Data\InferenceRequest(
        messages: \Cognesy\Messages\Messages::fromString('Hello'),
    ));
    expect($response->hasUsage())->toBeTrue()
        ->and($response->usage()->inputTokens)->toBe(11)
        ->and($response->usage()->outputTokens)->toBe(22);
});

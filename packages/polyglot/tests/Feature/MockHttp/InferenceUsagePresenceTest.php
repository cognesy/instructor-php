<?php declare(strict_types=1);

use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Data\InferenceResponse;
use Cognesy\Polyglot\Inference\Inference;
use Cognesy\Polyglot\Inference\InferenceRuntime;
use Cognesy\Polyglot\Tests\Support\TestConfig;

it('preserves usage presence at pending response and stream final boundaries', function (
    bool $streaming, ?array $usage, bool $reported,
) {
    $payload = ['choices' => [['message' => ['content' => 'answer'], 'finish_reason' => 'stop']]];
    $terminal = ['choices' => [['delta' => [], 'finish_reason' => 'stop']]];
    if ($usage !== null) {
        $payload['usage'] = $usage;
        $terminal['usage'] = $usage;
    }
    $mock = new MockHttpDriver();
    $route = $mock->on()->post('https://api.openai.com/v1/chat/completions')->times(1);
    if ($streaming) {
        $route->withStream(true)->replySSEFromJson([
            ['choices' => [['delta' => ['content' => 'answer']]]],
            $terminal,
        ]);
    } else {
        $route->replyJson($payload);
    }
    $http = (new HttpClientBuilder())->withDriver($mock)->create();
    $pending = Inference::fromRuntime(InferenceRuntime::fromConfig(TestConfig::llm('openai'), httpClient: $http))
        ->create(new InferenceRequest(messages: Messages::fromString('Hello'), options: ['stream' => $streaming]));

    if ($streaming) {
        iterator_to_array($pending->stream()->deltas());
        expect($pending->stream()->final()->hasUsage())->toBe($reported);
    }
    $response = $pending->response();
    expect($response->message()->content()->toString())->toBe('answer')
        ->and($response->hasUsage())->toBe($reported)
        ->and(InferenceResponse::fromArray($response->toArray())->hasUsage())->toBe($reported)
        ->and($pending->response())->toBe($response);
})->with([true, false])->with([
    'missing' => [null, false],
    'zero' => [['prompt_tokens' => 0, 'completion_tokens' => 0], true],
    'measured' => [['prompt_tokens' => 3, 'completion_tokens' => 2], true],
]);

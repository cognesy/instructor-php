<?php declare(strict_types=1);

use Cognesy\Http\Data\HttpResponse;
use Cognesy\Polyglot\Inference\Contracts\CanTranslateInferenceResponse;
use Cognesy\Polyglot\Inference\Data\InferenceResponse;
use Cognesy\Polyglot\Inference\Drivers;

dataset('response usage adapters', [
    'OpenAI' => [
        new Drivers\OpenAI\OpenAIResponseAdapter(new Drivers\OpenAI\OpenAIUsageFormat()),
        ['choices' => [['message' => ['role' => 'assistant', 'content' => 'answer']]]],
        'usage', ['prompt_tokens' => 0, 'completion_tokens' => 0],
    ],
    'OpenAI reasoning' => [
        new Drivers\OpenAICompatible\OpenAICompatibleReasoningAdapter(new Drivers\OpenAI\OpenAIUsageFormat()),
        ['choices' => [['message' => ['role' => 'assistant', 'content' => '<think>plan</think>answer']]]],
        'usage', ['prompt_tokens' => 0, 'completion_tokens' => 0],
    ],
    'Anthropic' => [
        new Drivers\Anthropic\AnthropicResponseAdapter(new Drivers\Anthropic\AnthropicUsageFormat()),
        ['content' => [['type' => 'text', 'text' => 'answer']]],
        'usage', ['input_tokens' => 0, 'output_tokens' => 0],
    ],
    'Gemini' => [
        new Drivers\Gemini\GeminiResponseAdapter(new Drivers\Gemini\GeminiUsageFormat()),
        ['candidates' => [['content' => ['parts' => [['text' => 'answer']]]]]],
        'usageMetadata', ['promptTokenCount' => 0, 'candidatesTokenCount' => 0],
    ],
    'CohereV2' => [
        new Drivers\CohereV2\CohereV2ResponseAdapter(new Drivers\CohereV2\CohereV2UsageFormat()),
        ['message' => ['content' => [['type' => 'text', 'text' => 'answer']]]],
        'usage', ['billed_units' => ['input_tokens' => 0, 'output_tokens' => 0]],
    ],
    'OpenResponses' => [
        new Drivers\OpenResponses\OpenResponsesResponseAdapter(new Drivers\OpenResponses\OpenResponsesUsageFormat()),
        ['output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'answer']]]]],
        'usage', ['input_tokens' => 0, 'output_tokens' => 0],
    ],
]);

it('preserves missing and explicit zero provider usage', function (
    CanTranslateInferenceResponse $adapter, array $payload, string $usageKey, array $zero,
) {
    $absent = $adapter->fromResponse(HttpResponse::sync(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));
    $payload[$usageKey] = $zero;
    $reported = $adapter->fromResponse(HttpResponse::sync(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));

    expect($absent)->toBeInstanceOf(InferenceResponse::class)
        ->and($absent->hasUsage())->toBeFalse()
        ->and($reported->hasUsage())->toBeTrue()
        ->and($reported->usage()->total())->toBe(0)
        ->and(InferenceResponse::fromArray($absent->toArray())->hasUsage())->toBeFalse()
        ->and(InferenceResponse::fromArray($reported->toArray())->hasUsage())->toBeTrue();
})->with('response usage adapters');

it('does not report null or empty provider usage as measured zero', function (
    CanTranslateInferenceResponse $adapter, array $payload, string $usageKey, array $zero, mixed $empty,
) {
    $payload[$usageKey] = $empty;
    $response = $adapter->fromResponse(HttpResponse::sync(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));

    expect($response->hasUsage())->toBeFalse();
})->with('response usage adapters')->with([[null], [[]]]);

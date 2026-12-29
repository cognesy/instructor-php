<?php declare(strict_types=1);

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Drivers;

it('retains explicit input zero without claiming missing output or detail counters', function (CanMapUsage $format, array $data) {
    $usage = $format->fromData($data);
    expect($usage->observation()->toArray())->toBe(['inputTokens' => 0])
        ->and(InferenceUsage::fromArray($usage->toArray())->observation()->toArray())->toBe(['inputTokens' => 0])
        ->and($format->fromData([])->observation()->toArray())->toBe([]);
})->with([
    [new Drivers\OpenAI\OpenAIUsageFormat(), ['usage' => ['prompt_tokens' => 0]]],
    [new Drivers\OpenResponses\OpenResponsesUsageFormat(), ['response' => ['usage' => ['input_tokens' => 0]]]],
    [new Drivers\Anthropic\AnthropicUsageFormat(), ['message' => ['usage' => ['input_tokens' => 0]]]],
    [new Drivers\Groq\GroqUsageFormat(), ['x_groq' => ['usage' => ['prompt_tokens' => 0]]]],
    [new Drivers\Gemini\GeminiUsageFormat(), ['usageMetadata' => ['promptTokenCount' => 0]]],
    [new Drivers\GeminiOAI\GeminiOAIUsageFormat(), ['usage' => ['prompt_tokens' => 0]]],
    [new Drivers\CohereV2\CohereV2UsageFormat(), ['delta' => ['usage' => ['billed_units' => ['input_tokens' => 0]]]]],
]);

it('reports cache and reasoning observations apart from the totals that include them', function () {
    $usage = (new Drivers\OpenAI\OpenAIUsageFormat())->fromData(['usage' => [
        'prompt_tokens' => 100, 'completion_tokens' => 50,
        'prompt_tokens_details' => ['cached_tokens' => 20],
        'completion_tokens_details' => ['reasoning_tokens' => 10],
    ]]);
    expect($usage->observation()->toArray())->toBe([
        'inputTokens' => 80, 'outputTokens' => 40, 'cacheReadTokens' => 20, 'reasoningTokens' => 10,
    ]);
});

it('combines Anthropic split observations without treating missing fields as zero', function () {
    $adapter = new Drivers\Anthropic\AnthropicResponseAdapter(new Drivers\Anthropic\AnthropicUsageFormat());
    $state = new \Cognesy\Polyglot\Inference\Streaming\InferenceStreamState();
    $events = [
        ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 0]]],
        ['type' => 'message_delta', 'usage' => ['output_tokens' => 5]],
        ['type' => 'message_stop'],
    ];
    foreach ($adapter->fromStreamDeltas(array_map(static fn($data) => json_encode($data, JSON_THROW_ON_ERROR), $events)) as $delta) {
        $state->applyDelta($delta);
    }
    expect($state->finalResponse()->usage()->observation()->toArray())->toBe([
        'inputTokens' => 10, 'cacheReadTokens' => 0, 'outputTokens' => 5,
    ]);
});

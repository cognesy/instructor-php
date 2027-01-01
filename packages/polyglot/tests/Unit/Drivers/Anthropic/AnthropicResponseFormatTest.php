<?php declare(strict_types=1);

use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Data\CachedInferenceContext;
use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Data\ToolChoice;
use Cognesy\Polyglot\Inference\Data\ToolDefinitions;
use Cognesy\Polyglot\Inference\Drivers\Anthropic\AnthropicBodyFormat;
use Cognesy\Polyglot\Inference\Drivers\Anthropic\AnthropicMessageFormat;

const ANTHROPIC_CITY_SCHEMA = [
    'type' => 'object',
    'x-title' => 'city',
    'properties' => ['name' => ['type' => 'string', 'nullable' => true]],
    'required' => ['name'],
];

const ANTHROPIC_CITY_FORMAT = [
    'type' => 'json_schema',
    'schema' => [
        'type' => 'object',
        'properties' => ['name' => ['type' => ['string', 'null']]],
        'required' => ['name'],
        'additionalProperties' => false,
    ],
];

function anthropicResponseFormatBody(InferenceRequest $request, array $configOptions = []): array {
    $config = new LLMConfig(driver: 'anthropic', model: 'claude-haiku-4-5', options: $configOptions);

    return (new AnthropicBodyFormat($config, new AnthropicMessageFormat()))->toRequestBody($request);
}

it('renders a JSON Schema response format as the output format', function () {
    $body = anthropicResponseFormatBody(new InferenceRequest(
        messages: Messages::fromString('Where?'),
        responseFormat: ResponseFormat::jsonSchema(ANTHROPIC_CITY_SCHEMA, 'city'),
    ));

    expect($body['output_config'])->toBe(['format' => ANTHROPIC_CITY_FORMAT])
        ->and($body)->not->toHaveKeys(['tools', 'tool_choice']);
});

it('renders the response format of the cached context', function () {
    $body = anthropicResponseFormatBody(new InferenceRequest(
        messages: Messages::fromString('Where?'),
        cachedContext: new CachedInferenceContext(
            responseFormat: ResponseFormat::jsonSchema(ANTHROPIC_CITY_SCHEMA, 'city'),
        ),
    ));

    expect($body['output_config']['format'])->toBe(ANTHROPIC_CITY_FORMAT);
});

it('keeps other output settings, and a raw format given by the caller', function () {
    $request = new InferenceRequest(
        messages: Messages::fromString('Where?'),
        responseFormat: ResponseFormat::jsonSchema(ANTHROPIC_CITY_SCHEMA, 'city'),
    );
    $rawFormat = ['type' => 'json_schema', 'schema' => ['type' => 'object', 'additionalProperties' => false]];

    expect(anthropicResponseFormatBody($request, ['output_config' => ['effort' => 'low']])['output_config'])
        ->toBe(['format' => ANTHROPIC_CITY_FORMAT, 'effort' => 'low'])
        ->and(anthropicResponseFormatBody($request, ['output_config' => ['format' => $rawFormat]])['output_config'])
        ->toBe(['format' => $rawFormat]);
});

it('sends tools together with the output format', function () {
    $body = anthropicResponseFormatBody(new InferenceRequest(
        messages: Messages::fromString('Where?'),
        tools: ToolDefinitions::fromArray([[
            'type' => 'function',
            'function' => ['name' => 'lookup', 'description' => 'Look up', 'parameters' => ['type' => 'object']],
        ]]),
        toolChoice: ToolChoice::auto(),
        responseFormat: ResponseFormat::jsonSchema(ANTHROPIC_CITY_SCHEMA, 'city'),
    ));

    expect($body['tool_choice']['type'])->toBe('auto')
        ->and($body['output_config']['format'])->toBe(ANTHROPIC_CITY_FORMAT);
});

it('sends no output format for text', function () {
    $body = anthropicResponseFormatBody(new InferenceRequest(
        messages: Messages::fromString('Where?'),
        responseFormat: ResponseFormat::text(),
    ));

    expect($body)->not->toHaveKey('output_config');
});

it('refuses a JSON Object format and names the alternative', function () {
    $request = new InferenceRequest(
        messages: Messages::fromString('Where?'),
        responseFormat: ResponseFormat::jsonObject(),
    );

    expect(fn () => anthropicResponseFormatBody($request))
        ->toThrow(InvalidArgumentException::class, 'Use a JSON Schema response format');
});

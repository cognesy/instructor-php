<?php

declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry;
use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Drivers\Nipux\NipuxBodyFormat;
use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIMessageFormat;

function nipuxTestConfig(): LLMConfig
{
    return LLMConfig::fromPreset('nipux')->withOverrides(['apiKey' => 'test-key']);
}

it('sends nullable fields as an explicit null type, which Nipux needs to return null', function () {
    $body = (new NipuxBodyFormat(nipuxTestConfig(), new OpenAIMessageFormat))->toRequestBody(new InferenceRequest(
        messages: Messages::fromString('Ada is 36.'),
        responseFormat: ResponseFormat::jsonSchema(
            schema: [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'phone' => ['type' => 'string', 'nullable' => true],
                ],
                'required' => ['name'],
            ],
            name: 'person',
            strict: true,
        ),
    ));
    $schema = $body['response_format']['json_schema']['schema'];

    expect($schema['properties']['phone'])->toBe(['type' => ['string', 'null']])
        ->and($schema['required'])->toBe(['name', 'phone'])
        ->and($body['max_completion_tokens'])->toBe(16384)
        ->and($body)->not->toHaveKey('max_tokens');
});

it('reads reasoning and usage from a recorded Nipux response', function () {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('https://api.nipux.com/v1/chat/completions')
        ->replyJson((string) file_get_contents(__DIR__.'/../../../Fixtures/nipux-reasoning-response.json'));
    $driver = InferenceDriverRegistry::default()->makeDriver(
        'nipux',
        nipuxTestConfig(),
        (new HttpClientBuilder)->withDriver($mock)->create(),
        new EventDispatcher,
    );

    $response = $driver->makeResponseFor(new InferenceRequest(messages: Messages::fromString('What is 17*23? Number only.')));

    expect($response->message()->content()->toString())->toBe('391')
        ->and($response->message()->reasoningContent())->toBe('17*23 = 391.')
        ->and($response->usage()->inputTokens)->toBe(34)
        ->and($response->usage()->outputTokens)->toBe(4)
        ->and($response->usage()->reasoningTokens)->toBe(12);
});

it('loads the bundled nipux preset', function () {
    $config = LLMConfig::fromPreset('nipux');

    expect(LLMConfig::presetNames())->toContain('nipux')
        ->and($config->driver)->toBe('nipux')
        ->and($config->apiUrl)->toBe('https://api.nipux.com/v1')
        ->and($config->endpoint)->toBe('/chat/completions')
        ->and($config->model)->toBe('blitz-1');
});

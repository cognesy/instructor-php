<?php

declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Messages\ContentPart;
use Cognesy\Messages\ContentParts;
use Cognesy\Messages\Message;
use Cognesy\Messages\Messages;
use Cognesy\Messages\ToolCall;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry;
use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Drivers\SubQ\SubQBodyFormat;
use Cognesy\Polyglot\Inference\Drivers\SubQ\SubQMessageFormat;

it('preserves max_tokens, normalizes max_completion_tokens, filters non-1 temperature, and enforces strict schema', function () {
    $config = new LLMConfig(
        apiUrl: 'https://api.subq.ai/v1',
        apiKey: 'test-key',
        endpoint: '/chat/completions',
        model: 'subq-savant-1.4',
        maxTokens: 16384,
        driver: 'subq',
    );
    $bodyFormat = new SubQBodyFormat($config, new SubQMessageFormat);

    $body = $bodyFormat->toRequestBody(new InferenceRequest(
        messages: Messages::fromArray([['role' => 'user', 'content' => 'Hello']]),
        model: 'subq-savant-1.4',
        responseFormat: ResponseFormat::jsonSchema(
            schema: [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'note' => ['type' => 'string', 'nullable' => true],
                ],
                'required' => ['name'],
            ],
            name: 'person',
            strict: true,
        ),
        options: ['temperature' => 0.0],
    ));

    expect($body['max_tokens'])->toBe(16384)
        ->and($body)->not->toHaveKey('max_completion_tokens')
        ->and($body)->not->toHaveKey('temperature')
        ->and($body['response_format']['json_schema']['schema']['required'])->toBe(['name', 'note'])
        ->and($body['response_format']['json_schema']['schema']['properties']['note']['type'])->toBe(['string', 'null']);

    $withTempOneAndCompatTokens = $bodyFormat->toRequestBody(new InferenceRequest(
        messages: Messages::fromArray([['role' => 'user', 'content' => 'Hello']]),
        model: 'subq-savant-1.4',
        options: ['temperature' => 1, 'max_completion_tokens' => 4096],
    ));

    expect($withTempOneAndCompatTokens['temperature'])->toBe(1)
        ->and($withTempOneAndCompatTokens['max_tokens'])->toBe(4096)
        ->and($withTempOneAndCompatTokens)->not->toHaveKey('max_completion_tokens');
});

it('replays encrypted reasoning on assistant text and tool-call turns', function () {
    $format = new SubQMessageFormat;
    $messages = Messages::fromMessages([
        new Message(role: 'user', content: 'Check weather'),
        new Message(role: 'assistant', parts: new ContentParts(
            ContentPart::reasoning('rt1.prd1.encrypted_tool_turn'),
            ContentPart::toolCall(new ToolCall('get_weather', ['city' => 'Paris'], 'call_1')),
        )),
        new Message(role: 'assistant', parts: new ContentParts(
            ContentPart::reasoning('rt1.prd1.encrypted_text_turn'),
            ContentPart::text('It is 21C in Paris.'),
        )),
    ]);

    $mapped = $format->map($messages);

    expect($mapped[1]['role'])->toBe('assistant')
        ->and($mapped[1]['reasoning'])->toBe('rt1.prd1.encrypted_tool_turn')
        ->and($mapped[1]['tool_calls'])->toHaveCount(1)
        ->and($mapped[2]['role'])->toBe('assistant')
        ->and($mapped[2]['content'])->toBe('It is 21C in Paris.')
        ->and($mapped[2]['reasoning'])->toBe('rt1.prd1.encrypted_text_turn');
});

it('extracts SubQ reasoning and usage details through the registered subq driver', function () {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('https://api.subq.ai/v1/chat/completions')
        ->replyJson([
            'id' => 'chatcmpl-subq-1',
            'object' => 'chat.completion',
            'model' => 'subq-savant-1.4',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => '90 days notice.',
                    'reasoning' => 'rt1.prd1.opaque_reasoning_blob',
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 58,
                'completion_tokens' => 44,
                'total_tokens' => 102,
                'prompt_tokens_details' => ['cached_tokens' => 12],
                'completion_tokens_details' => ['reasoning_tokens' => 32],
            ],
        ]);
    $http = (new HttpClientBuilder)->withDriver($mock)->create();
    $config = new LLMConfig(
        apiUrl: 'https://api.subq.ai/v1',
        apiKey: 'test-key',
        endpoint: '/chat/completions',
        model: 'subq-savant-1.4',
        maxTokens: 16384,
        driver: 'subq',
    );
    $driver = InferenceDriverRegistry::default()->makeDriver('subq', $config, $http, new EventDispatcher);

    $response = $driver->makeResponseFor(new InferenceRequest(
        messages: Messages::fromArray([['role' => 'user', 'content' => 'How much notice?']]),
        model: 'subq-savant-1.4',
    ));

    expect($response->message()->toString())->toBe('90 days notice.')
        ->and($response->message()->reasoningContent())->toBe('rt1.prd1.opaque_reasoning_blob')
        ->and($response->usage()->inputTokens)->toBe(46)
        ->and($response->usage()->outputTokens)->toBe(12)
        ->and($response->usage()->cacheReadTokens)->toBe(12)
        ->and($response->usage()->reasoningTokens)->toBe(32);
});

it('loads bundled subq and subq-responses LLM presets', function () {
    $chat = LLMConfig::fromPreset('subq');
    $responses = LLMConfig::fromPreset('subq-responses');

    expect(LLMConfig::presetNames())->toContain('subq', 'subq-responses')
        ->and($chat->driver)->toBe('subq')
        ->and($chat->apiUrl)->toBe('https://api.subq.ai/v1')
        ->and($chat->endpoint)->toBe('/chat/completions')
        ->and($chat->model)->toBe('subq-savant-1.4')
        ->and($chat->maxTokens)->toBe(16384)
        ->and($responses->driver)->toBe('subq-responses')
        ->and($responses->apiUrl)->toBe('https://api.subq.ai/v1')
        ->and($responses->endpoint)->toBe('/responses')
        ->and($responses->model)->toBe('subq-savant-1.4')
        ->and($responses->maxTokens)->toBe(16384);
});

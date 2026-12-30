<?php

use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Inference;

it('handles tool calls in non-streaming Gemini response', function () {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post(null)
        ->urlStartsWith('https://generativelanguage.googleapis.com/v1beta')
        ->replyJson([
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'functionCall' => [
                            'name' => 'search',
                            'args' => ['q' => 'Hello']
                        ]
                    ]]
                ],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
        ]);

    $http = (new HttpClientBuilder())->withDriver($mock)->create();

    $response = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('gemini'), httpClient: $http))
        ->withModel('gemini-1.5-flash')
        ->withMessages(\Cognesy\Messages\Messages::fromString('Search'))
        ->response();

    expect($response->message()->hasToolCalls())->toBeTrue();
    $tool = $response->message()->toolCalls()->first();
    expect($tool->name())->toBe('search');
    expect($tool->value('q'))->toBe('Hello');
});

it('sends a tool call without arguments back to Gemini', function (): void {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post(null)
        ->urlStartsWith('https://generativelanguage.googleapis.com/v1beta')
        ->replyJson([
            'candidates' => [[
                'content' => ['parts' => [['functionCall' => ['name' => 'count_unread', 'args' => new stdClass()]]]],
                'finishReason' => 'STOP',
            ]],
        ]);
    $http = (new HttpClientBuilder())->withDriver($mock)->create();
    $inference = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('gemini'), httpClient: $http));

    $messages = Messages::fromString('How many unread mails do I have?');
    $toolCall = $inference->withMessages($messages)->response()->message();
    $inference->withMessages($messages->appendMessage($toolCall))->response();

    expect($mock->getLastRequest()?->body()->toString())
        ->toContain('"functionCall":{"name":"count_unread","args":{}}');
});

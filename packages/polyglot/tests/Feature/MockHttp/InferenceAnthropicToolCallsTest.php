<?php

use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Messages\ContentPart;
use Cognesy\Messages\ContentParts;
use Cognesy\Messages\Message;
use Cognesy\Messages\Messages;
use Cognesy\Messages\ToolResult;
use Cognesy\Polyglot\Inference\Inference;

it('handles tool calls in non-streaming Anthropic response', function () {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post('https://api.anthropic.com/v1/messages')
        ->replyJson([
            'content' => [[ 'type' => 'tool_use', 'id' => 'call_1', 'name' => 'get_weather', 'input' => ['city' => 'Paris'] ]],
            'stop_reason' => 'tool_use',
        ]);
    $http = (new HttpClientBuilder())->withDriver($mock)->create();

    $response = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('anthropic'), httpClient: $http))
        ->withModel('claude-3-haiku-20240307')
        ->withMessages(\Cognesy\Messages\Messages::fromString('Weather'))
        ->response();

    expect($response->message()->hasToolCalls())->toBeTrue();
    $tool = $response->message()->toolCalls()->first();
    expect($tool->name())->toBe('get_weather');
    expect($tool->value('city'))->toBe('Paris');
});

it('sends a tool call without arguments and its "0" result back to Anthropic', function (): void {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post('https://api.anthropic.com/v1/messages')
        ->replyJson([
            'content' => [[ 'type' => 'tool_use', 'id' => 'call_1', 'name' => 'count_unread', 'input' => new stdClass() ]],
            'stop_reason' => 'tool_use',
        ]);
    $http = (new HttpClientBuilder())->withDriver($mock)->create();
    $inference = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('anthropic'), httpClient: $http));

    $messages = Messages::fromString('How many unread mails do I have?');
    $toolCall = $inference->withMessages($messages)->response()->message();
    $toolResult = new Message(role: 'tool', parts: new ContentParts(
        ContentPart::toolResult(ToolResult::success('0', 'call_1', 'count_unread')),
    ));
    $inference->withMessages($messages->appendMessage($toolCall)->appendMessage($toolResult))->response();

    expect($mock->getLastRequest()?->body()->toString())
        ->toContain('{"type":"tool_use","id":"call_1","name":"count_unread","input":{}}')
        ->toContain('{"type":"tool_result","tool_use_id":"call_1","content":"0"}');
});

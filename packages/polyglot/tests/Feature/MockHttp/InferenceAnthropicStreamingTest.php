<?php

use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Polyglot\Inference\Inference;

it('streams partial responses and assembles final content (Anthropic SSE)', function () {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post('https://api.anthropic.com/v1/messages')
        ->withStream(true)
        ->replySSEFromJson([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hel']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'lo']],
            'event: message_stop',
        ], addDone: false);
    $http = (new HttpClientBuilder())->withDriver($mock)->create();

    $stream = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('anthropic'), httpClient: $http))
        ->withModel('claude-3-haiku-20240307')
        ->withMessages(\Cognesy\Messages\Messages::fromString('Greet'))
        ->withStreaming(true)
        ->stream();

    iterator_to_array($stream->deltas());
    $final = $stream->final();
    expect($final)->not->toBeNull();
    expect($final->message()->content()->toString())->toBe('Hello');
});

it('streams thinking deltas as reasoning content (Anthropic SSE)', function (): void {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post('https://api.anthropic.com/v1/messages')
        ->withStream(true)
        ->replySSEFromJson([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Need ']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'a greeting.']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Hello']],
            'event: message_stop',
        ], addDone: false);
    $http = (new HttpClientBuilder())->withDriver($mock)->create();

    $stream = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('anthropic'), httpClient: $http))
        ->withMessages(\Cognesy\Messages\Messages::fromString('Greet'))
        ->withStreaming(true)
        ->stream();

    $reasoning = '';
    foreach ($stream->deltas() as $delta) {
        $reasoning .= $delta->messageChunks->reasoningDelta();
    }

    expect($reasoning)->toBe('Need a greeting.')
        ->and($stream->final()->message()->reasoningContent())->toBe('Need a greeting.')
        ->and($stream->final()->message()->content()->toString())->toBe('Hello');
});

it('correctly accumulates cumulative token usage in streaming (regression test)', function () {
    $mock = new MockHttpDriver();
    $mock->on()
        ->post('https://api.anthropic.com/v1/messages')
        ->withStream(true)
        ->replySSEFromJson([
            // Chunk 1: First text with cumulative token count
            [
                'type' => 'content_block_start',
                'index' => 0,
                'content_block' => ['type' => 'text', 'text' => ''],
            ],
            [
                'type' => 'content_block_delta',
                'index' => 0,
                'delta' => ['text' => 'Hello'],
                'usage' => ['input_tokens' => 150, 'output_tokens' => 1]
            ],
            // Chunk 2: More text with cumulative token count (not incremental!)
            [
                'type' => 'content_block_delta',
                'index' => 0,
                'delta' => ['text' => ' there'],
                'usage' => ['input_tokens' => 150, 'output_tokens' => 3]  // Total so far, not +2
            ],
            // Chunk 3: Final text with final cumulative totals
            [
                'type' => 'content_block_delta',
                'index' => 0,
                'delta' => ['text' => '!'],
                'usage' => ['input_tokens' => 150, 'output_tokens' => 4]  // Final total
            ],
            // Final message stop event
            [
                'type' => 'message_delta',
                'delta' => ['stop_reason' => 'end_turn'],
                'usage' => ['input_tokens' => 150, 'output_tokens' => 4]
            ],
            'event: message_stop',
        ], addDone: false);

    $http = (new HttpClientBuilder())->withDriver($mock)->create();

    $stream = Inference::fromRuntime(\Cognesy\Polyglot\Inference\InferenceRuntime::fromConfig(\Cognesy\Polyglot\Tests\Support\TestConfig::llm('anthropic'), httpClient: $http))
        ->withModel('claude-3-haiku-20240307')
        ->withMessages(\Cognesy\Messages\Messages::fromString('Test cumulative usage'))
        ->withStreaming(true)
        ->stream();

    // Collect all visible deltas to verify accumulation behavior
    $deltas = iterator_to_array($stream->deltas());
    $final = $stream->final();

    // Verify final content is assembled correctly
    expect($final->message()->content()->toString())->toBe('Hello there!');

    // CRITICAL REGRESSION TEST: Token counts should NOT be additive
    // Before fix: input tokens would grow exponentially: 150 -> 300 -> 450 -> 600
    // After fix: input tokens should stay at the maximum cumulative value: 150
    $finalUsage = $final->usage();
    expect($finalUsage)->not->toBeNull();

    // These should be the final cumulative totals, NOT the sum of all chunks
    expect($finalUsage->inputTokens)->toBe(150)
        ->and($finalUsage->outputTokens)->toBe(4);

    // Verify that we're not getting exponential growth that would trigger overflow protection
    expect($finalUsage->inputTokens)->toBeLessThan(1000)  // Well below the 1M safety limit
        ->and($finalUsage->outputTokens)->toBeLessThan(100);

    // Verify intermediate accumulation doesn't cause exponential growth
    expect(count($deltas))->toBeGreaterThan(1);  // We should have multiple chunks

    // Each delta should have reasonable token counts (not exponentially growing)
    foreach ($deltas as $delta) {
        if ($delta->usage !== null) {
            expect($delta->usage->inputTokens)->toBeLessThanOrEqual(150)
                ->and($delta->usage->outputTokens)->toBeLessThanOrEqual(4);
        }
    }
});

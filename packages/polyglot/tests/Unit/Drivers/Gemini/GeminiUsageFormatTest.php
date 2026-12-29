<?php declare(strict_types=1);

use Cognesy\Polyglot\Inference\Drivers\Gemini\GeminiUsageFormat;

it('reports thinking tokens as reasoning tokens', function () {
    $usage = (new GeminiUsageFormat())->fromData(['usageMetadata' => [
        'promptTokenCount' => 100,
        'candidatesTokenCount' => 20,
        'thoughtsTokenCount' => 50,
    ]]);

    expect($usage->reasoningTokens)->toBe(50)
        ->and($usage->output())->toBe(70)
        ->and($usage->total())->toBe(170)
        ->and($usage->observation()->toArray())->toBe([
            'inputTokens' => 100, 'outputTokens' => 20, 'reasoningTokens' => 50,
        ]);
});

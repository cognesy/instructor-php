<?php declare(strict_types=1);

use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\PartialInferenceDelta;
use Cognesy\Polyglot\Inference\Streaming\InferenceStreamState;

it('keeps usage absent until a stream observation arrives', function () {
    $state = new InferenceStreamState();
    $state->applyDelta(new PartialInferenceDelta());

    expect($state->partialResponse()->hasUsage())->toBeFalse()
        ->and($state->finalResponse()->hasUsage())->toBeFalse()
        ->and($state->usage()->total())->toBe(0);
});

it('retains explicit zero usage across later deltas without usage', function (bool $cumulative) {
    $state = new InferenceStreamState();
    $state->applyDelta(new PartialInferenceDelta(usage: new InferenceUsage(), usageIsCumulative: $cumulative));
    $state->applyDelta(new PartialInferenceDelta());

    expect($state->partialResponse()->hasUsage())->toBeTrue()
        ->and($state->finalResponse()->hasUsage())->toBeTrue()
        ->and($state->finalResponse()->usage()->total())->toBe(0);
})->with([true, false]);

it('keeps an earlier response snapshot absent after later usage arrives', function () {
    $state = new InferenceStreamState();
    $partial = $state->partialResponse();
    $state->applyDelta(new PartialInferenceDelta(usage: new InferenceUsage(inputTokens: 7)));

    expect($partial->hasUsage())->toBeFalse()
        ->and($state->finalResponse()->hasUsage())->toBeTrue()
        ->and($state->finalResponse()->usage()->inputTokens)->toBe(7);
});

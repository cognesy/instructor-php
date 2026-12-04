<?php declare(strict_types=1);

use Cognesy\Messages\Message;
use Cognesy\Polyglot\Inference\Data\InferenceResponse;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;

it('preserves absent usage through response copies and serialization', function () {
    $response = new InferenceResponse();
    $copy = $response->withMessage(Message::asAssistant('answer'))->with(isPartial: true);
    $restored = InferenceResponse::fromArray($copy->toArray());

    expect($response->hasUsage())->toBeFalse()
        ->and($response->usage()->total())->toBe(0)
        ->and($response->usage())->toBe($response->usage())
        ->and($copy->hasUsage())->toBeFalse()
        ->and($copy->toArray()['usage'])->toBeNull()
        ->and($restored->hasUsage())->toBeFalse();
});

it('preserves explicitly reported zero through response copies and serialization', function () {
    $response = new InferenceResponse(usage: new InferenceUsage());
    $copy = $response->with(finishReason: 'stop');
    $restored = InferenceResponse::fromArray($copy->toArray());

    expect($response->hasUsage())->toBeTrue()
        ->and($copy->hasUsage())->toBeTrue()
        ->and($copy->usage())->toBe($response->usage())
        ->and($restored->hasUsage())->toBeTrue()
        ->and($restored->usage()->total())->toBe(0);
});

it('records supplied usage when copying a response without usage', function () {
    $response = new InferenceResponse();
    $copy = $response->with(usage: new InferenceUsage(inputTokens: 7));

    expect($response->hasUsage())->toBeFalse()
        ->and($copy->hasUsage())->toBeTrue()
        ->and(InferenceResponse::fromArray($copy->toArray())->usage()->inputTokens)->toBe(7);
});

it('does not infer reported usage from a legacy payload without usage', function () {
    $payload = (new InferenceResponse())->toArray();
    unset($payload['usage']);

    expect(InferenceResponse::fromArray($payload)->hasUsage())->toBeFalse();
});

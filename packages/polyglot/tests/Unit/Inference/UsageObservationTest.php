<?php declare(strict_types=1);

use Cognesy\Polyglot\Inference\Data\{InferenceUsage, UsageObservation};

it('preserves reported zero separately from missing counters through copies and serialization', function () {
    $usage = new InferenceUsage(inputTokens: 0, observation: new UsageObservation(['inputTokens' => 0]));
    expect($usage->observation()->toArray())->toBe(['inputTokens' => 0])
        ->and($usage->with()->observation()->toArray())->toBe(['inputTokens' => 0])
        ->and(InferenceUsage::fromArray($usage->toArray())->observation()->toArray())->toBe(['inputTokens' => 0])
        ->and(InferenceUsage::fromArray(['input' => 0])->observation()->toArray())->toBe([]);
});

it('invalidates provenance when legacy public counters are changed', function () {
    $usage = new InferenceUsage(inputTokens: 7, outputTokens: 3,
        observation: new UsageObservation(['inputTokens' => 7, 'outputTokens' => 3]));
    expect($usage->with(inputTokens: 8)->observation()->toArray())->toBe(['outputTokens' => 3]);
    $usage->inputTokens = 9;
    expect($usage->observation()->toArray())->toBe(['outputTokens' => 3])
        ->and($usage->toArray()['reported'])->toBe(['outputTokens' => 3]);
});

it('distinguishes partial cumulative snapshots from independent sums', function () {
    $input = new UsageObservation(['inputTokens' => 7]);
    $output = new UsageObservation(['outputTokens' => 3]);
    expect($input->cumulative($output)->toArray())->toBe(['inputTokens' => 7, 'outputTokens' => 3])
        ->and($input->plus($output)->toArray())->toBe([])
        ->and($input->plus($input)->toArray())->toBe(['inputTokens' => 14]);
});

it('rejects invalid reported counters', function (array $counts) {
    expect(fn() => new UsageObservation($counts))->toThrow(InvalidArgumentException::class);
})->with([[['extra' => 1]], [['inputTokens' => -1]], [['inputTokens' => '0']], [['inputTokens' => null]]]);

it('rejects addition overflow', function () {
    $value = new UsageObservation(['inputTokens' => PHP_INT_MAX]);
    expect(fn() => $value->plus($value))->toThrow(InvalidArgumentException::class);
});

it('matches individual observations without calculating an overflowing legacy total', function () {
    $usage = new InferenceUsage(inputTokens: PHP_INT_MAX, outputTokens: PHP_INT_MAX,
        observation: new UsageObservation(['inputTokens' => PHP_INT_MAX]));
    expect($usage->observation()->toArray())->toBe(['inputTokens' => PHP_INT_MAX]);
});

it('does not regain incremental completeness after a legacy unreported contribution', function () {
    $state = new \Cognesy\Polyglot\Inference\Streaming\StreamingUsageState();
    $state->apply(new InferenceUsage(inputTokens: 2), false);
    $state->apply(new InferenceUsage(inputTokens: 3,
        observation: new UsageObservation(['inputTokens' => 3])), false);
    expect($state->toUsage()->inputTokens)->toBe(5)
        ->and($state->toUsage()->observation()->toArray())->toBe([]);
});

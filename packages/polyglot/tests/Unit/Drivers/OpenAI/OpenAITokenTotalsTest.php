<?php declare(strict_types=1);

use Cognesy\Polyglot\Inference\Data\InferencePricing;
use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIUsageFormat;
use Cognesy\Polyglot\Inference\Drivers\OpenResponses\OpenResponsesUsageFormat;
use Cognesy\Polyglot\Inference\Pricing\FlatRateCostCalculator;

function openAITokenUsage(int $prompt, int $completion, ?int $cached, ?int $reasoning, ?int $total): array {
    return ['usage' => array_filter([
        'prompt_tokens' => $prompt,
        'completion_tokens' => $completion,
        'total_tokens' => $total,
        'prompt_tokens_details' => ['cached_tokens' => $cached],
        'completion_tokens_details' => ['reasoning_tokens' => $reasoning],
    ], static fn(mixed $value): bool => $value !== null)];
}

dataset('openai-shaped formats', [
    'chat completions' => [new OpenAIUsageFormat()],
    'responses' => [new OpenResponsesUsageFormat()],
]);

it('counts each token once', function (
    object $format, array $reported, array $expected, int $total,
): void {
    $usage = $format->fromData(openAITokenUsage(...$reported));

    expect([$usage->inputTokens, $usage->outputTokens, $usage->cacheReadTokens, $usage->reasoningTokens])->toBe($expected)
        ->and($usage->total())->toBe($total)
        ->and(array_sum($usage->observation()->toArray()))->toBe($total);
})->with('openai-shaped formats')->with([
    // reported: prompt, completion, cached, reasoning, total => input, output, cache read, reasoning
    'reasoning inside completion' => [[75, 1186, 0, 1024, 1261], [75, 162, 0, 1024], 1261],
    'cached inside prompt' => [[2400, 100, 1600, 0, 2500], [800, 100, 1600, 0], 2500],
    'no grand total' => [[100, 50, 20, 10, null], [80, 40, 20, 10], 150],
    'no details' => [[100, 50, null, null, 150], [100, 50, 0, 0], 150],
    'reasoning beside completion' => [[32, 9, 0, 94, 135], [32, 9, 0, 94], 135],
    'reasoning beside a larger completion' => [[32, 100, 8, 40, 172], [24, 100, 8, 40], 172],
    'reasoning exceeding completion without a grand total' => [[32, 9, 0, 94, null], [32, 9, 0, 94], 135],
]);

it('charges the reported tokens once', function (object $format): void {
    $usage = $format->fromData(openAITokenUsage(1_000_000, 1_000_000, 400_000, 600_000, 2_000_000));
    $pricing = InferencePricing::fromArray(['input' => 1.0, 'output' => 10.0]);

    expect((new FlatRateCostCalculator())->calculate($usage, $pricing)->total)->toBe(11.0);
})->with('openai-shaped formats');

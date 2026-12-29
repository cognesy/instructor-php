<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\OpenResponses;

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAITokenTotals;

/**
 * Extracts usage information from OpenResponses API responses.
 *
 * OpenResponses uses the same usage format as Chat Completions:
 * - prompt_tokens, less cached tokens → inputTokens
 * - completion_tokens, less reasoning tokens → outputTokens
 * - prompt_tokens_details.cached_tokens → cacheReadTokens
 * - completion_tokens_details.reasoning_tokens → reasoningTokens
 */
class OpenResponsesUsageFormat implements CanMapUsage
{
    #[\Override]
    public function fromData(array $data): InferenceUsage {
        $usage = $data['usage'] ?? ($data['response']['usage'] ?? []);

        $promptDetails = $usage['prompt_tokens_details'] ?? $usage['input_tokens_details'] ?? [];
        $completionDetails = $usage['completion_tokens_details'] ?? $usage['output_tokens_details'] ?? [];

        return OpenAITokenTotals::fromReported(
            prompt: $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null,
            completion: $usage['completion_tokens'] ?? $usage['output_tokens'] ?? null,
            cached: $promptDetails['cached_tokens'] ?? null,
            reasoning: $completionDetails['reasoning_tokens'] ?? null,
            total: $usage['total_tokens'] ?? null,
        )->toUsage();
    }
}

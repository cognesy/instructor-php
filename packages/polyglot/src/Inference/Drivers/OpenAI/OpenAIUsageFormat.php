<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\OpenAI;

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;

class OpenAIUsageFormat implements CanMapUsage
{
    #[\Override]
    public function fromData(array $data): InferenceUsage {
        $usage = $data['usage'] ?? [];

        return OpenAITokenTotals::fromReported(
            prompt: $usage['prompt_tokens'] ?? null,
            completion: $usage['completion_tokens'] ?? null,
            cached: $usage['prompt_tokens_details']['cached_tokens'] ?? null,
            reasoning: $usage['completion_tokens_details']['reasoning_tokens']
                ?? $usage['prompt_tokens_details']['reasoning_tokens']
                ?? null,
            total: $usage['total_tokens'] ?? null,
        )->toUsage();
    }
}

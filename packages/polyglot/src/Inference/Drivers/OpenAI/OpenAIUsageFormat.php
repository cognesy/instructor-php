<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\OpenAI;

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\UsageObservation;

class OpenAIUsageFormat implements CanMapUsage
{
    #[\Override]
    public function fromData(array $data): InferenceUsage {
        $usage = $data['usage'] ?? [];

        return new InferenceUsage(
            observation: UsageObservation::fromNullable([
                'inputTokens' => $usage['prompt_tokens'] ?? null,
                'outputTokens' => $usage['completion_tokens'] ?? null,
                'cacheReadTokens' => $usage['prompt_tokens_details']['cached_tokens'] ?? null,
                'reasoningTokens' => $usage['completion_tokens_details']['reasoning_tokens']
                    ?? $usage['prompt_tokens_details']['reasoning_tokens'] ?? null,
            ]),
            inputTokens: (int) ($usage['prompt_tokens'] ?? 0),
            outputTokens: (int) ($usage['completion_tokens'] ?? 0),
            cacheWriteTokens: 0,
            cacheReadTokens: (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0),
            reasoningTokens: (int) (
                $usage['completion_tokens_details']['reasoning_tokens']
                ?? $usage['prompt_tokens_details']['reasoning_tokens']
                ?? 0
            ),
        );
    }
}

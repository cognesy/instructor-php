<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\GeminiOAI;

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\UsageObservation;

class GeminiOAIUsageFormat implements CanMapUsage
{
    #[\Override]
    public function fromData(array $data): InferenceUsage {
        return new InferenceUsage(
            observation: UsageObservation::fromNullable([
                'inputTokens' => $data['usage']['prompt_tokens'] ?? null,
                'outputTokens' => $data['usage']['completion_tokens'] ?? null,
            ]),
            inputTokens: (int) ($data['usage']['prompt_tokens'] ?? 0),
            outputTokens: (int) ($data['usage']['completion_tokens'] ?? 0),
            cacheWriteTokens: 0,
            cacheReadTokens: 0,
            reasoningTokens: 0,
        );
    }
}

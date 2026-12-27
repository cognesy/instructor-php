<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Gemini;

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\UsageObservation;

class GeminiUsageFormat implements CanMapUsage
{
    #[\Override]
    public function fromData(array $data) : InferenceUsage {
        return new InferenceUsage(
            observation: UsageObservation::fromNullable([
                'inputTokens' => $data['usageMetadata']['promptTokenCount'] ?? null,
                'outputTokens' => $data['usageMetadata']['candidatesTokenCount'] ?? null,
                'reasoningTokens' => $data['usageMetadata']['thoughtsTokenCount'] ?? null,
            ]),
            inputTokens: (int) ($data['usageMetadata']['promptTokenCount'] ?? 0),
            outputTokens: (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0),
            cacheWriteTokens: 0,
            cacheReadTokens: 0,
            reasoningTokens: (int) ($data['usageMetadata']['thoughtsTokenCount'] ?? 0),
        );
    }
}

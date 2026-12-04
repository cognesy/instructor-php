<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Anthropic;

use Cognesy\Polyglot\Inference\Contracts\CanMapUsage;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\UsageObservation;

class AnthropicUsageFormat implements CanMapUsage
{
    #[\Override]
    public function fromData(array $data) : InferenceUsage {
        return new InferenceUsage(
            observation: UsageObservation::fromNullable([
                'inputTokens' => $data['usage']['input_tokens'] ?? $data['message']['usage']['input_tokens'] ?? null,
                'outputTokens' => $data['usage']['output_tokens'] ?? $data['message']['usage']['output_tokens'] ?? null,
                'cacheWriteTokens' => $data['usage']['cache_creation_input_tokens'] ?? $data['message']['usage']['cache_creation_input_tokens'] ?? null,
                'cacheReadTokens' => $data['usage']['cache_read_input_tokens'] ?? $data['message']['usage']['cache_read_input_tokens'] ?? null,
            ]),
            inputTokens: (int) ($data['usage']['input_tokens']
                ?? $data['message']['usage']['input_tokens']
                ?? 0),
            outputTokens: (int) ($data['usage']['output_tokens']
                ?? $data['message']['usage']['output_tokens']
                ?? 0),
            cacheWriteTokens: (int) ($data['usage']['cache_creation_input_tokens']
                ?? $data['message']['usage']['cache_creation_input_tokens']
                ?? 0),
            cacheReadTokens: (int) ($data['usage']['cache_read_input_tokens']
                ?? $data['message']['usage']['cache_read_input_tokens']
                ?? 0),
            reasoningTokens: 0,
        );
    }
}

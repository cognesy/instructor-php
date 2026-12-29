<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\SubQ;

use Cognesy\Polyglot\Inference\Drivers\OpenAICompatible\OpenAICompatibleBodyFormat;

/**
 * SubQ Savant Chat Completions request body: OpenAI-compatible with three provider deltas —
 * uses `max_tokens` (not `max_completion_tokens`), fixes `temperature` at `1` (any other
 * value returns 400 `unsupported_value`), and enforces OpenAI strict JSON Schema rules.
 */
class SubQBodyFormat extends OpenAICompatibleBodyFormat
{
    #[\Override]
    protected function filterOptions(array $options): array
    {
        if (array_key_exists('temperature', $options) && (float) $options['temperature'] !== 1.0) {
            unset($options['temperature']);
        }

        return $options;
    }

    #[\Override]
    protected function normalizeTokenLimits(array $requestBody): array
    {
        if (array_key_exists('max_completion_tokens', $requestBody)) {
            $requestBody['max_tokens'] = $requestBody['max_completion_tokens'];
            unset($requestBody['max_completion_tokens']);
        }

        return $requestBody;
    }

    #[\Override]
    protected function usesOpenAIStrictSchemas(): bool
    {
        return true;
    }
}

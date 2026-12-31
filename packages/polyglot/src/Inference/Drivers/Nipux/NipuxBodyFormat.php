<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Nipux;

use Cognesy\Polyglot\Inference\Drivers\OpenAICompatible\OpenAICompatibleBodyFormat;

/**
 * Nipux Chat Completions request body: OpenAI-compatible with one provider delta. Nipux ignores
 * the `nullable: true` schema keyword, so without an explicit `null` type the model invents
 * values for missing fields instead of returning null.
 */
class NipuxBodyFormat extends OpenAICompatibleBodyFormat
{
    #[\Override]
    protected function usesOpenAIStrictSchemas(): bool
    {
        return true;
    }
}

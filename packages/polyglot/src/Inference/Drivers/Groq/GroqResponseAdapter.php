<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Groq;

use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIResponseAdapter;

final class GroqResponseAdapter extends OpenAIResponseAdapter
{
    #[\Override]
    protected function hasUsageData(array $data): bool {
        return !empty($data['x_groq']['usage']) || parent::hasUsageData($data);
    }
}

<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\SubQ;

use Cognesy\Messages\Enums\MessageRole;
use Cognesy\Messages\Message;
use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIMessageFormat;

/**
 * SubQ Savant Chat Completions message mapper.
 *
 * Preserves SubQ's encrypted `reasoning` field on assistant turns so multi-turn
 * conversations and tool loops can replay prior reasoning unchanged.
 */
class SubQMessageFormat extends OpenAIMessageFormat
{
    #[\Override]
    protected function toNativeTextMessage(Message $message): array
    {
        $native = parent::toNativeTextMessage($message);
        if ($message->role() === MessageRole::Assistant && $message->reasoningContent() !== '') {
            $native['reasoning'] = $message->reasoningContent();
        }

        return $native;
    }

    #[\Override]
    protected function toNativeToolCall(Message $message): array
    {
        $native = parent::toNativeToolCall($message);
        if ($message->reasoningContent() !== '') {
            $native['reasoning'] = $message->reasoningContent();
        }

        return $native;
    }
}

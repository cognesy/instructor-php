<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\CohereV2;

use Cognesy\Http\Data\HttpResponse;
use Cognesy\Polyglot\Inference\Assembly\AssistantMessageAssembler;
use Cognesy\Messages\ToolCalls;
use Cognesy\Polyglot\Inference\Data\InferenceResponse;
use Cognesy\Polyglot\Inference\Data\PartialInferenceDelta;
use Cognesy\Messages\ToolCallId;
use Cognesy\Polyglot\Inference\Data\ToolCallIdByStreamIndex;
use Cognesy\Messages\ToolCall;
use Cognesy\Polyglot\Inference\Data\ToolCallDelta;
use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIResponseAdapter;
use Cognesy\Polyglot\Inference\Errors\ProviderErrorClassifier;
use RuntimeException;

class CohereV2ResponseAdapter extends OpenAIResponseAdapter
{
    private int $generatedToolCallId = 0;

    #[\Override]
    public function fromStreamDeltas(iterable $eventBodies, ?HttpResponse $responseData = null): iterable {
        $this->generatedToolCallId = 0;

        yield from parent::fromStreamDeltas($eventBodies, $responseData);
    }

    #[\Override]
    public function fromResponse(HttpResponse $response): InferenceResponse {
        $data = $this->decodeJsonData($response->body(), 'Cohere V2 response payload');
        if (!isset($data['message']) || !is_array($data['message'])) {
            throw new RuntimeException('Malformed Cohere V2 response payload: missing `message` object.');
        }

        return new InferenceResponse(
            finishReason: $data['finish_reason'] ?? '',
            usage: match ($this->hasUsageData($data)) {
                true => $this->usageFormat->fromData($data),
                false => null,
            },
            responseData: $response,
            message: AssistantMessageAssembler::fromParts($this->makeAssistantParts($data))->message(),
        );
    }

    /**
     * Cohere v2 reports a failed generation under `delta.error` of its `message-end` event.
     *
     * @param array<string,mixed> $data
     * @return array<array-key,mixed>|null
     */
    #[\Override]
    protected function streamErrorPayload(array $data): ?array {
        $delta = $data['delta'] ?? null;

        return match (true) {
            is_array($delta) && ProviderErrorClassifier::isErrorPayload($delta) => $delta,
            default => parent::streamErrorPayload($data),
        };
    }

    /**
     * Tool-call fields are populated by fromStreamDeltas() from
     * extractStreamToolDeltas() — do not parse `tool_calls` here.
     */
    #[\Override]
    protected function fromDecodedStreamData(array $data, ?HttpResponse $responseData = null): PartialInferenceDelta {
        return new PartialInferenceDelta(
            messageChunks: \Cognesy\Polyglot\Inference\Data\AssistantMessageChunks::empty()
                ->withTextDelta('openai:text:0', $this->makeContentDelta($data)),
            finishReason: $data['delta']['finish_reason'] ?? '',
            usage: $this->hasUsageData($data) ? $this->usageFormat->fromData($data) : null,
            responseData: $responseData,
        );
    }

    /**
     * Cohere v2 reports streamed usage under `delta.usage`, not the top-level
     * `usage` its OpenAI-shaped parent reads — CohereV2UsageFormat::fromData()
     * accepts both, so the guard must too. Note this adapter leaves
     * usageIsCumulative false, so the incremental branch of
     * StreamingUsageState::apply() applies.
     *
     * @param array<string,mixed> $data
     */
    #[\Override]
    protected function hasUsageData(array $data): bool {
        return !empty($data['usage']) || !empty($data['delta']['usage']);
    }

    #[\Override]
    public function toEventBody(string $data): string|bool {
        if (!str_starts_with($data, 'data:')) {
            return '';
        }
        $data = trim(substr($data, 5));
        return match(true) {
            $data === '[DONE]' => false,
            default => $data,
        };
    }

    // OVERRIDES - HELPERS ///////////////////////////////////

    #[\Override]
    protected function makeContent(array $data): string {
        return $data['message']['content'][0]['text'] ?? '';
    }

    #[\Override]
    protected function makeToolCalls(array $data) : ToolCalls {
        return ToolCalls::fromArray(array_map(
            callback: fn(array $call) => $this->makeToolCall($call),
            array: $data['message']['tool_calls'] ?? [],
        ));
    }

    #[\Override]
    protected function makeToolCall(array $data) : ?ToolCall {
        if (empty($data)) {
            return null;
        }
        if (!isset($data['function'])) {
            return null;
        }
        if (!isset($data['id'])) {
            return null;
        }
        return ToolCall::fromArray($data['function'] ?? [])->withId($data['id'] ?? '');
    }

    #[\Override]
    protected function makeContentDelta(array $data): string {
        $deltaContent = match(true) {
            ([] !== ($data['delta']['message']['content'] ?? [])) => $this->normalizeContent($data['delta']['message']['content']),
            default => '',
        };
        return $deltaContent;
    }

    protected function normalizeContent(array|string $content) : string {
        return is_array($content) ? $content['text'] : $content;
    }

    /**
     * @return list<ToolCallDelta>
     */
    #[\Override]
    protected function extractStreamToolDeltas(
        array $data,
        ?ToolCallIdByStreamIndex $toolIdByIndex = null,
    ): array {
        $toolIdByIndex = $toolIdByIndex ?? new ToolCallIdByStreamIndex();
        $toolCalls = $data['delta']['message']['tool_calls'] ?? [];
        if (!is_array($toolCalls) || $toolCalls === []) {
            return [];
        }

        // Cohere may send one tool call object or an array of tool calls.
        if (array_key_exists('function', $toolCalls)) {
            $toolCalls = [$toolCalls];
        }

        $toolDeltas = [];
        foreach ($toolCalls as $index => $call) {
            if (!is_array($call)) {
                continue;
            }

            $function = $call['function'] ?? [];
            if (!is_array($function)) {
                continue;
            }

            $indexKey = (string)$index;
            $id = (string)($function['id'] ?? $call['id'] ?? '');
            if ($id !== '' && $indexKey !== '') {
                $toolIdByIndex->remember($indexKey, ToolCallId::fromString($id));
            }

            $remembered = $indexKey !== '' ? $toolIdByIndex->forIndex($indexKey) : null;
            $resolvedId = match (true) {
                $id !== '' => $id,
                $remembered !== null => $remembered->toString(),
                default => $this->nextGeneratedToolCallId(),
            };
            $toolDeltas[] = new ToolCallDelta(
                id: $resolvedId,
                name: (string)($function['name'] ?? ''),
                args: (string)($function['arguments'] ?? ''),
            );
        }

        return $toolDeltas;
    }

    private function nextGeneratedToolCallId(): string
    {
        $this->generatedToolCallId += 1;

        return 'cohere-stream:' . $this->generatedToolCallId;
    }
}

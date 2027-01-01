<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Anthropic;

use Cognesy\Messages\Enums\MessageRole;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Contracts\CanMapMessages;
use Cognesy\Polyglot\Inference\Contracts\CanMapRequestBody;
use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Data\ToolDefinition;
use InvalidArgumentException;

class AnthropicBodyFormat implements CanMapRequestBody
{
    public function __construct(
        protected LLMConfig $config,
        protected CanMapMessages $messageFormat,
        protected bool $defaultParallelToolCalls = false
    ) {}

    #[\Override]
    public function toRequestBody(InferenceRequest $request): array
    {
        $options = $this->withOutputFormat(
            options: array_merge($this->config->options, $request->options()),
            format: $request->withCacheApplied()->responseFormat(),
        );

        $parallelToolCalls = (bool) ($options['parallel_tool_calls'] ?? $this->defaultParallelToolCalls);
        unset(
            $options['parallel_tool_calls'],
        );

        $requestBody = array_merge(array_filter([
            'model' => $request->model() ?: $this->config->model,
            'max_tokens' => $options['max_tokens'] ?? $this->config->maxTokens,
            'system' => $this->toSystemMessages($request),
            'messages' => $this->toMessages($request),
        ], static fn (mixed $value): bool => (bool) $value), $options);

        if ($request->hasTools()) {
            $requestBody['tools'] = $this->toTools($request);
            $requestBody['tool_choice'] = $this->toToolChoice($request, $parallelToolCalls);
        }

        return array_filter($requestBody, fn ($value) => $value !== null && $value !== [] && $value !== '');
    }

    // INTERNAL /////////////////////////////////////////////

    /**
     * Adds the schema to the other `output_config` settings, such as `effort`. A raw format
     * among the options wins, like every other raw option.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function withOutputFormat(array $options, ResponseFormat $format): array
    {
        return match ($format->type()) {
            'text' => $options,
            'json_schema' => [...$options, 'output_config' => [
                'format' => ['type' => 'json_schema', 'schema' => AnthropicJsonSchema::normalize($format->schema())],
                ...($options['output_config'] ?? []),
            ]],
            default => throw new InvalidArgumentException(
                "Anthropic has no response format '{$format->type()}'. Use a JSON Schema response format instead.",
            ),
        };
    }

    protected function toTools(InferenceRequest $request): array
    {
        $cachedTools = $request->cachedContext()?->tools()->all() ?? [];
        $tools = $request->tools();

        $result = [];
        foreach ($cachedTools as $tool) {
            $result[] = $this->toAnthropicTool($tool);
        }

        $count = count($result);
        if ($count > 0) {
            // set cache marker on last tool entry
            $result[$count - 1]['cache_control'] = AnthropicCache::control($request->cachedContext()?->ttl());
        }

        foreach ($tools->all() as $tool) {
            $result[] = $this->toAnthropicTool($tool);
        }

        return $result;
    }

    private function toAnthropicTool(ToolDefinition $tool): array
    {
        return [
            'name' => $tool->name(),
            'description' => $tool->description(),
            'input_schema' => $tool->parameters(),
        ];
    }

    protected function toToolChoice(InferenceRequest $request, bool $parallelToolCalls): array
    {
        $cachedToolChoice = $request->cachedContext()?->toolChoice();
        $toolChoice = $request->toolChoice()->isEmpty()
            ? ($cachedToolChoice ?? $request->toolChoice())
            : $request->toolChoice();
        $tools = $request->tools();

        return match (true) {
            $tools->isEmpty() => [],
            $toolChoice->isEmpty() => [
                'type' => 'auto',
                'disable_parallel_tool_use' => ! $parallelToolCalls,
            ],
            $toolChoice->isSpecific() => [
                'type' => 'tool',
                'name' => $toolChoice->functionName(),
                'disable_parallel_tool_use' => ! $parallelToolCalls,
            ],
            default => [
                'type' => $this->mapToolChoice($toolChoice->mode()),
                'disable_parallel_tool_use' => ! $parallelToolCalls,
            ],
        };
    }

    protected function mapToolChoice(string $choice): string
    {
        return match ($choice) {
            'auto' => 'auto',
            'required' => 'any',
            default => 'auto',
        };
    }

    protected function toSystemMessages(InferenceRequest $request): array
    {
        $cachedMessages = $request->cachedContext()?->messages() ?? Messages::empty();

        $systemCached = AnthropicCache::markBlocks(
            $this->toSystemEntries($cachedMessages->headWithRoles([MessageRole::System, MessageRole::Developer])),
            $request->cachedContext()?->ttl(),
        );

        $systemMessages = $request->messages()
            ->headWithRoles([MessageRole::System, MessageRole::Developer]);

        return [...$systemCached, ...$this->toSystemEntries($systemMessages)];
    }

    protected function toSystemEntries(
        Messages $messages,
    ): array {
        $textFragments = [];
        foreach ($messages->messageList()->all() as $message) {
            foreach ($message->content()->partsList()->all() as $contentPart) {
                if (! $contentPart->hasText() || trim($contentPart->toString()) === '') {
                    continue;
                }
                $textFragments[] = match (true) {
                    $contentPart->has('cache_control') => [
                        'type' => 'text',
                        'text' => $contentPart->toString(),
                        'cache_control' => $contentPart->get('cache_control'),
                    ],
                    default => [
                        'type' => 'text',
                        'text' => $contentPart->toString(),
                    ],
                };
            }
        }

        return $textFragments;
    }

    protected function toMessages(InferenceRequest $request): array
    {
        $cachedMessages = $request->cachedContext()?->messages() ?? Messages::empty();

        $postSystemCached = AnthropicCache::markMessages(
            $this->messageFormat->map($cachedMessages->tailAfterRoles([MessageRole::System, MessageRole::Developer])),
            $request->cachedContext()?->ttl(),
        );

        $postSystemMessages = $request->messages()
            ->tailAfterRoles([MessageRole::System, MessageRole::Developer]);

        return [...$postSystemCached, ...$this->messageFormat->map($postSystemMessages)];
    }
}

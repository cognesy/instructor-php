<?php declare(strict_types=1);

namespace Cognesy\Instructor\Tests\Support;

use Cognesy\Http\Contracts\CanSendHttpRequests;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Data\HttpRequest;
use Cognesy\Http\Data\HttpResponse;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Http\Drivers\Mock\MockHttpResponseFactory;

/**
 * Offline stand-in for Anthropic's Messages API. It answers as the public documentation says
 * the API does, so a test fails on a request that the real service would refuse:
 *
 * - forced tool use on models without it: 400
 *   https://platform.claude.com/docs/en/api/errors#forced-tool-use-not-supported
 * - a JSON output schema outside the supported subset: 400
 *   https://platform.claude.com/docs/en/build-with-claude/structured-outputs/schema-rules
 */
final class FakeAnthropicMessagesApi
{
    public const MODELS_WITHOUT_FORCED_TOOLS = [
        'claude-fable-5-1',
        'claude-fable-5-2',
        'claude-mythos-5-1',
        'claude-mythos-5-2',
        'claude-opus-5-5',
        'claude-opus-5-6',
        'claude-sonnet-5-5',
        'claude-sonnet-5-6',
    ];

    private const SCHEMA_KEYWORDS = [
        'type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'const', 'anyOf', 'allOf',
        '$ref', '$defs', 'definitions', 'default', 'title', 'description', 'format', 'pattern', 'minItems',
        'minLength', 'maxLength',
    ];

    private MockHttpDriver $http;

    /** @param array<string, mixed> $answer */
    public function __construct(private readonly array $answer) {
        $this->http = new MockHttpDriver();
        $this->http->addResponse(fn (HttpRequest $request): HttpResponse => $this->respond($request));
    }

    public function client(): CanSendHttpRequests {
        return (new HttpClientBuilder())->withDriver($this->http)->create();
    }

    /** @return array<string, mixed> */
    public function lastBody(): array {
        return $this->http->getLastRequest()?->body()->toArray() ?? [];
    }

    public function requestCount(): int {
        return count($this->http->getReceivedRequests());
    }

    private function respond(HttpRequest $request): HttpResponse {
        $body = $request->body()->toArray();
        $refusal = $this->refusalOf($body);

        return match (true) {
            $refusal !== null => MockHttpResponseFactory::json(
                ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => $refusal]],
                statusCode: 400,
            ),
            (bool) ($body['stream'] ?? false) => $this->streamedAnswer($body),
            default => $this->wholeAnswer($body),
        };
    }

    private function refusalOf(array $body): ?string {
        $isForced = in_array($body['tool_choice']['type'] ?? '', ['tool', 'any'], true);
        $cannotForce = in_array($body['model'] ?? '', self::MODELS_WITHOUT_FORCED_TOOLS, true);

        return match (true) {
            $isForced && $cannotForce => 'tool_choice: type "tool" and "any" are not supported for this model.',
            isset($body['output_config']['format']) => $this->schemaFaultOf($body['output_config']['format']['schema'] ?? []),
            default => null,
        };
    }

    private function schemaFaultOf(array $schema): ?string {
        $unknown = array_diff(array_keys($schema), self::SCHEMA_KEYWORDS);
        $isObject = in_array('object', (array) ($schema['type'] ?? []), true);

        return match (true) {
            $unknown !== [] => 'output_config.format.schema: unsupported keyword ' . implode(', ', $unknown),
            $isObject && ($schema['additionalProperties'] ?? null) !== false
                => "output_config.format.schema: For 'object' type, 'additionalProperties' must be explicitly set to false",
            isset($schema['anyOf']) && array_intersect(['type', 'properties', 'enum'], array_keys($schema)) !== []
                => 'output_config.format.schema: anyOf cannot stand beside type, properties or enum',
            isset($schema['enum']) && is_array($schema['type'] ?? null)
                => 'output_config.format.schema: a nullable enum must be a branch of anyOf',
            ($schema['minItems'] ?? 0) > 1 => 'output_config.format.schema: minItems supports only 0 and 1',
            default => $this->firstNestedFaultOf($schema),
        };
    }

    private function firstNestedFaultOf(array $schema): ?string {
        $nested = [
            ...array_values($schema['properties'] ?? []),
            ...array_values($schema['$defs'] ?? []),
            ...array_values($schema['definitions'] ?? []),
            ...($schema['anyOf'] ?? []),
            ...($schema['allOf'] ?? []),
            ...(isset($schema['items']) ? [$schema['items']] : []),
        ];
        foreach ($nested as $child) {
            $fault = $this->schemaFaultOf($child);
            if ($fault !== null) {
                return $fault;
            }
        }

        return null;
    }

    private function wholeAnswer(array $body): HttpResponse {
        $json = json_encode($this->answer, JSON_THROW_ON_ERROR);
        $content = match (isset($body['tool_choice'])) {
            true => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $body['tool_choice']['name'], 'input' => $this->answer],
            false => ['type' => 'text', 'text' => $json],
        };

        return MockHttpResponseFactory::json([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $body['model'],
            'content' => [$content],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]);
    }

    private function streamedAnswer(array $body): HttpResponse {
        $isTool = isset($body['tool_choice']);
        $start = match ($isTool) {
            true => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $body['tool_choice']['name'], 'input' => []],
            false => ['type' => 'text', 'text' => ''],
        };
        $deltas = array_map(
            static fn (string $part): array => match ($isTool) {
                true => ['type' => 'input_json_delta', 'partial_json' => $part],
                false => ['type' => 'text_delta', 'text' => $part],
            },
            str_split(json_encode($this->answer, JSON_THROW_ON_ERROR), 9),
        );

        return MockHttpResponseFactory::sse([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $start],
            ...array_map(
                static fn (array $delta): array => ['type' => 'content_block_delta', 'index' => 0, 'delta' => $delta],
                $deltas,
            ),
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5]],
        ], addDone: false);
    }
}

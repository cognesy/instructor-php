<?php declare(strict_types=1);

use Cognesy\Instructor\Enums\OutputMode;
use Cognesy\Instructor\Exceptions\StructuredOutputRecoveryException;
use Cognesy\Instructor\StructuredOutput;
use Cognesy\Instructor\StructuredOutputRuntime;
use Cognesy\Instructor\Tests\Support\FakeAnthropicMessagesApi;
use Cognesy\Polyglot\Inference\Config\LLMConfig;

/**
 * Instructor forces a tool call by default. Newer Anthropic models answer a forced call with
 * HTTP 400, so every extraction on them failed, and the JSON Schema mode could not take its
 * place because Polyglot refused to send a schema to Anthropic.
 */
enum ForcedToolChoiceStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}

final class ForcedToolChoiceAddress
{
    public string $city;
    public ?string $street;
}

final class ForcedToolChoiceUser
{
    public string $name;
    public int $age;
    public ?ForcedToolChoiceStatus $status;
    public ForcedToolChoiceAddress $address;
    /** @var string[] */
    public array $tags;
}

const FORCED_TOOL_CHOICE_ANSWER = [
    'name' => 'Alex',
    'age' => 30,
    'status' => 'active',
    'address' => ['city' => 'Oslo', 'street' => null],
    'tags' => ['a', 'b'],
];

function forcedToolChoiceRuntime(FakeAnthropicMessagesApi $api, string $model): StructuredOutputRuntime {
    return StructuredOutputRuntime::fromConfig(
        config: new LLMConfig(
            driver: 'anthropic',
            apiUrl: 'https://api.anthropic.com/v1',
            apiKey: 'test',
            endpoint: '/messages',
            model: $model,
        ),
        httpClient: $api->client(),
    );
}

function forcedToolChoiceExtraction(StructuredOutputRuntime $runtime): StructuredOutput {
    return (new StructuredOutput($runtime))
        ->withMessages('Alex, 30, lives in Oslo.')
        ->withResponseClass(ForcedToolChoiceUser::class);
}

function expectForcedToolChoiceUser(mixed $user): void {
    expect($user)->toBeInstanceOf(ForcedToolChoiceUser::class)
        ->and($user->name)->toBe('Alex')
        ->and($user->age)->toBe(30)
        ->and($user->status)->toBe(ForcedToolChoiceStatus::Active)
        ->and($user->address->city)->toBe('Oslo')
        ->and($user->address->street)->toBeNull()
        ->and($user->tags)->toBe(['a', 'b']);
}

it('extracts with default settings from a model that refuses forced tool calls', function (string $model) {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);

    expectForcedToolChoiceUser(forcedToolChoiceExtraction(forcedToolChoiceRuntime($api, $model))->get());

    expect($api->lastBody())->not->toHaveKey('tool_choice')
        ->and($api->lastBody()['output_config']['format']['type'])->toBe('json_schema');
})->with(FakeAnthropicMessagesApi::MODELS_WITHOUT_FORCED_TOOLS);

it('streams with default settings from a model that refuses forced tool calls', function () {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);
    $stream = forcedToolChoiceExtraction(forcedToolChoiceRuntime($api, 'claude-opus-5-6'))->stream();

    $updates = iterator_to_array($stream->partials(), preserve_keys: false);

    expectForcedToolChoiceUser($stream->finalValue());
    expect(count($updates))->toBeGreaterThan(1);
});

it('follows the model of the request, not only the one of the runtime', function () {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);
    $runtime = forcedToolChoiceRuntime($api, 'claude-haiku-4-5');

    expectForcedToolChoiceUser(forcedToolChoiceExtraction($runtime)->withModel('claude-sonnet-5-6')->get());
    expect($api->lastBody())->not->toHaveKey('tool_choice');

    expectForcedToolChoiceUser(forcedToolChoiceExtraction($runtime)->get());
    expect($api->lastBody()['tool_choice']['type'])->toBe('tool');
});

it('keeps the forced tool call for models that accept it or are not in the catalog', function (string $model) {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);

    expectForcedToolChoiceUser(forcedToolChoiceExtraction(forcedToolChoiceRuntime($api, $model))->get());

    expect($api->lastBody()['tool_choice']['type'])->toBe('tool')
        ->and($api->lastBody())->not->toHaveKey('output_config');
})->with(['claude-haiku-4-5', 'claude-opus-4-6', 'claude-not-in-the-catalog']);

it('sends the schema to Anthropic when JSON Schema mode is chosen', function () {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);
    $runtime = forcedToolChoiceRuntime($api, 'claude-haiku-4-5')->withOutputMode(OutputMode::JsonSchema);

    expectForcedToolChoiceUser(forcedToolChoiceExtraction($runtime)->get());

    expect($api->lastBody()['output_config']['format']['type'])->toBe('json_schema');
});

it('sends the definitions along when the schema uses object references', function () {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);
    $runtime = forcedToolChoiceRuntime($api, 'claude-opus-5-6');
    $runtime = $runtime->withConfig($runtime->config()->withUseObjectReferences(true));

    expectForcedToolChoiceUser(forcedToolChoiceExtraction($runtime)->get());

    $schema = $api->lastBody()['output_config']['format']['schema'];
    expect($schema['properties']['address']['$ref'])->toBe('#/$defs/ForcedToolChoiceAddress')
        ->and($schema['$defs']['ForcedToolChoiceAddress']['properties'])->toHaveKeys(['city', 'street']);
});

it('keeps the chosen mode when it is not the forced tool call', function () {
    $api = new FakeAnthropicMessagesApi(FORCED_TOOL_CHOICE_ANSWER);
    $runtime = forcedToolChoiceRuntime($api, 'claude-opus-5-6')->withOutputMode(OutputMode::MdJson);

    expectForcedToolChoiceUser(forcedToolChoiceExtraction($runtime)->get());

    expect($api->lastBody())->not->toHaveKeys(['tool_choice', 'output_config']);
});

it('repairs an invalid answer without forcing a tool call', function () {
    $api = new FakeAnthropicMessagesApi(['name' => 'Alex', 'age' => 'thirty']);
    $runtime = forcedToolChoiceRuntime($api, 'claude-opus-5-6')->withMaxRetries(1);

    expect(fn () => forcedToolChoiceExtraction($runtime)->get())
        ->toThrow(StructuredOutputRecoveryException::class);

    expect($api->requestCount())->toBe(2)
        ->and($api->lastBody())->not->toHaveKey('tool_choice')
        ->and($api->lastBody()['output_config']['format']['type'])->toBe('json_schema');
});

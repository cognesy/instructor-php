<?php declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Polyglot\Inference\InferenceRuntime;
use Cognesy\Polyglot\Inference\Models\ModelCatalog;
use Cognesy\Polyglot\Inference\Models\SupportStatus;
use Cognesy\Polyglot\Tests\Support\FakeInferenceDriver;

function capabilitiesRuntime(string $driverName, string $defaultModel, ?ModelCatalog $models = null): InferenceRuntime {
    return new InferenceRuntime(
        driver: new FakeInferenceDriver(),
        events: new EventDispatcher(),
        models: $models,
        driverName: $driverName,
        defaultModel: $defaultModel,
    );
}

it('reports the packaged facts of the requested or the default model', function () {
    $runtime = capabilitiesRuntime('anthropic', 'claude-opus-5-6');

    expect($runtime->modelCapabilities('')->forcedToolChoice)->toBe(SupportStatus::Unsupported)
        ->and($runtime->modelCapabilities('claude-haiku-4-5')->forcedToolChoice)->toBe(SupportStatus::Supported)
        ->and($runtime->modelCapabilities('not-in-the-catalog')->forcedToolChoice)->toBe(SupportStatus::Unknown);
});

it('reports unknown facts when the driver or the model has no name', function () {
    expect(capabilitiesRuntime('', 'claude-opus-5-6')->modelCapabilities('')->forcedToolChoice)->toBe(SupportStatus::Unknown)
        ->and(capabilitiesRuntime('anthropic', '')->modelCapabilities('')->forcedToolChoice)->toBe(SupportStatus::Unknown);
});

it('reads only the catalog that the application gave', function () {
    $models = ModelCatalog::fromArray(['version' => 'v1', 'models' => [[
        'driver' => 'anthropic',
        'model' => 'claude-opus-5-6',
        'capabilities' => ['forcedToolChoice' => 'supported'],
    ]]]);

    $runtime = capabilitiesRuntime('anthropic', 'claude-opus-5-6', $models);

    expect($runtime->modelCapabilities('')->forcedToolChoice)->toBe(SupportStatus::Supported)
        ->and($runtime->modelCapabilities('claude-sonnet-5-6')->forcedToolChoice)->toBe(SupportStatus::Unknown);
});

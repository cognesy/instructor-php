---
title: Extending Polyglot
description: Register custom drivers or build a runtime with your own wiring.
---

Polyglot ships with drivers for over 25 LLM providers, several embeddings
providers, and TypeSafe structured decisions. When you need to integrate a
provider that is not bundled, each operation family exposes an explicit driver
extension point.


## Custom Inference Drivers

Inference drivers implement the `CanProcessInferenceRequest` interface, which defines two
methods:

```php
interface CanProcessInferenceRequest
{
    public function makeResponseFor(InferenceRequest $request): InferenceResponse;

    /** @return iterable<PartialInferenceDelta> */
    public function makeStreamDeltasFor(InferenceRequest $request): iterable;

}
```

| Method | Purpose |
|---|---|
| `makeResponseFor()` | Send a synchronous request and return the complete response |
| `makeStreamDeltasFor()` | Send a streaming request and yield partial deltas |

### Registering a Driver Class

The simplest approach is to provide a class string. Polyglot will instantiate it with the
standard constructor signature `($config, $httpClient, $events)`:

```php
<?php

use App\Polyglot\AcmeInferenceDriver;
use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Inference;

$drivers = InferenceDriverRegistry::default()
    ->withDriver('acme', AcmeInferenceDriver::class);

$config = new LLMConfig(
    driver: 'acme',
    apiUrl: 'https://api.acme.com/v1',
    apiKey: (string) getenv('ACME_API_KEY'),
    endpoint: '/chat/completions',
    model: 'acme-large',
);

$text = Inference::fromConfig($config, drivers: $drivers)
    ->withMessages(Messages::fromString('Hello from Acme!'))
    ->get();
```

### Registering a Driver Spec

If your provider speaks the OpenAI wire protocol, you do not need a driver class. Register an
`InferenceDriverSpec` naming the parts that differ; everything you leave out defaults to the
OpenAI implementation:

```php
<?php

use Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry;
use Cognesy\Polyglot\Inference\Drivers\InferenceDriverSpec;

$drivers = InferenceDriverRegistry::default()
    ->withDriver('acme', new InferenceDriverSpec(
        bodyFormat: AcmeBodyFormat::class,
    ));
```

The spec's other fields -- `requestAdapter`, `responseAdapter`, `usageFormat`, `messageFormat`
-- take the same treatment. All bundled providers use this same declarative shape. Providers
whose wire protocol or endpoint differs name those provider-specific collaborators in the row;
they do not need a provider driver class.

To change *behaviour* rather than composition, subclass `BaseInferenceRequestDriver` and name it
in the spec. The spec still assembles the five collaborators for it:

```php
<?php

use Cognesy\Polyglot\Inference\Drivers\OpenAI\OpenAIBodyFormat;
use Cognesy\Polyglot\Inference\Drivers\BaseInferenceRequestDriver;

final class LoggingDriver extends BaseInferenceRequestDriver
{
    #[\Override]
    public function makeResponseFor($request): \Cognesy\Polyglot\Inference\Data\InferenceResponse {
        // Add logging, metrics, request transformation, etc.
        return parent::makeResponseFor($request);
    }
}

$drivers = InferenceDriverRegistry::default()
    ->withDriver('custom', new InferenceDriverSpec(
        bodyFormat: OpenAIBodyFormat::class,
        driverClass: LoggingDriver::class,
    ));
```

### Registering a Driver Factory

`withDriver()` also accepts a class-string or any callable receiving `LLMConfig`,
`CanSendHttpRequests` and `CanHandleEvents` and returning a `CanProcessInferenceRequest`. Use
this when construction needs logic a spec cannot express -- reading an environment variable,
choosing between implementations, wiring a decorator:

```php
<?php

use Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry;

$drivers = InferenceDriverRegistry::default()
    ->withDriver('custom', fn($config, $httpClient, $events) => new AcmeDriver($config, $httpClient, $events))
    ->withDriver('custom-by-name', AcmeDriver::class);
```

### Using the Registry with InferenceRuntime

You can pass the driver registry directly when building a runtime:

```php
<?php

use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Inference;
use Cognesy\Polyglot\Inference\InferenceRuntime;

$runtime = InferenceRuntime::fromConfig(
    config: $config,
    drivers: $drivers,
);

$inference = Inference::fromRuntime($runtime);
```

Or use the `drivers` parameter on `Inference::fromConfig()` or `Inference::using()`:

```php
<?php

use Cognesy\Polyglot\Inference\Inference;

$text = Inference::using('acme', drivers: $drivers)
    ->withMessages(Messages::fromString('Hello!'))
    ->get();
```

### Implementing a Full Driver

When building a driver from scratch, you will typically need to implement several adapter
components:

1. **Request Adapter** -- transforms `InferenceRequest` into the provider's HTTP request format
2. **Body Format** -- structures the request body according to the provider's API schema
3. **Message Format** -- converts Polyglot's message format to the provider's format
4. **Response Adapter** -- parses the provider's HTTP response into `InferenceResponse`
5. **Usage Format** -- extracts token usage information from the response

For the request adapter, extend `BaseHttpRequestAdapter` rather than implementing
`CanTranslateInferenceRequest` directly. It owns the request-building skeleton and leaves you
the only two methods that vary between providers:

```php
<?php

use Cognesy\Polyglot\Inference\Data\InferenceRequest;
use Cognesy\Polyglot\Inference\Drivers\BaseHttpRequestAdapter;

final class AcmeRequestAdapter extends BaseHttpRequestAdapter
{
    #[\Override]
    protected function toUrl(InferenceRequest $request): string {
        return "{$this->config->apiUrl}{$this->config->endpoint}";
    }

    #[\Override]
    protected function toHeaders(InferenceRequest $request): array {
        return [
            'X-Acme-Key' => $this->config->apiKey,
            'Content-Type' => 'application/json; charset=utf-8',
        ];
    }
}
```

All bundled providers follow this modular adapter pattern and are declared as an
`InferenceDriverSpec`. OpenAI-compatible providers use the default adapters where possible;
native protocols and providers with custom URLs or headers select bespoke request or response
adapters in their spec row. See `InferenceDriverRegistry::default()` for the complete table.


## Custom Embeddings Drivers

Embeddings drivers implement the `CanHandleVectorization` interface:

```php
interface CanHandleVectorization
{
    public function handle(EmbeddingsRequest $request): EmbeddingsResponse;
}
```

The driver owns its complete provider boundary: translating the request, sending it, decoding
the provider payload, and adapting that payload into an `EmbeddingsResponse`. Callers never
receive the intermediate HTTP response.

### Migrating a v2.6 Embeddings Driver

This signature changes in v2.7 and cannot be shimmed by PHP. Update custom implementations in
the same deployment that upgrades Polyglot:

```diff
- public function handle(EmbeddingsRequest $request): HttpResponse;
- public function fromData(array $data): ?EmbeddingsResponse;
+ public function handle(EmbeddingsRequest $request): EmbeddingsResponse;
```

Move the HTTP response decoding and response-adapter call into `handle()`. Drivers extending
`BaseEmbedDriver` inherit the v2.7 implementation unless they override `handle()` themselves.

Register a custom embeddings driver using the `EmbeddingsDriverRegistry` registry, the same
pattern used for inference drivers:

```php
<?php

use App\Polyglot\AcmeEmbeddingsDriver;
use Cognesy\Polyglot\Embeddings\Config\EmbeddingsConfig;
use Cognesy\Polyglot\Embeddings\Creation\EmbeddingsDriverRegistry;
use Cognesy\Polyglot\Embeddings\Embeddings;
use Cognesy\Polyglot\Embeddings\EmbeddingsRuntime;

$drivers = EmbeddingsDriverRegistry::default()
    ->withDriver('acme', AcmeEmbeddingsDriver::class);

$config = new EmbeddingsConfig(
    driver: 'acme',
    apiUrl: 'https://api.acme.com/v1',
    apiKey: (string) getenv('ACME_API_KEY'),
    endpoint: '/embeddings',
    model: 'acme-embed-v1',
);

$embeddings = Embeddings::fromRuntime(
    EmbeddingsRuntime::fromConfig($config, drivers: $drivers)
);
```

Like inference drivers, you can also pass a callable factory instead of a class string:

```php
<?php

use App\Polyglot\AcmeEmbeddingsDriver;
use Cognesy\Polyglot\Embeddings\Creation\EmbeddingsDriverRegistry;

$drivers = EmbeddingsDriverRegistry::default()
    ->withDriver('acme', function ($config, $httpClient, $events) {
        return new AcmeEmbeddingsDriver($config, $httpClient, $events);
    });
```

> **Note:** The `EmbeddingsDriverRegistry` is immutable -- each mutation returns a new instance,
> matching the same pattern as `InferenceDriverRegistry`.


## Removing or Replacing Bundled Drivers

The `InferenceDriverRegistry` is immutable -- each mutation returns a new instance. You can
remove a bundled driver or replace it entirely:

```php
<?php

use Cognesy\Polyglot\Inference\Creation\InferenceDriverRegistry;

// Remove a driver
$drivers = InferenceDriverRegistry::default()
    ->withoutDriver('ollama');

// Replace a driver
$drivers = InferenceDriverRegistry::default()
    ->withDriver('openai', MyCustomOpenAIDriver::class);
```


## Bundled Drivers

For reference, Polyglot bundles the following inference drivers:

| Driver Name | Built from |
|---|---|
| `a21` | spec: `A21BodyFormat` |
| `anthropic` | spec: `AnthropicBodyFormat` + `AnthropicRequestAdapter` |
| `azure` | spec: `OpenAIBodyFormat` + `AzureOpenAIRequestAdapter` |
| `bedrock-openai` | spec: `OpenAICompatibleBodyFormat` + `BedrockOpenAIRequestAdapter` |
| `cerebras` | spec: `CerebrasBodyFormat` |
| `cohere` | spec: `CohereV2BodyFormat` + `CohereV2RequestAdapter` |
| `deepseek` | spec: `DeepseekBodyFormat` |
| `fireworks` | spec: `FireworksBodyFormat` |
| `gemini` | spec: `GeminiBodyFormat` + `GeminiRequestAdapter` |
| `gemini-oai` | spec: `GeminiOAIBodyFormat` + `GeminiOAIRequestAdapter` |
| `glm` | spec: `GlmBodyFormat` |
| `groq` | spec: `GroqBodyFormat` |
| `huggingface` | spec: `HuggingFaceBodyFormat` + `HuggingFaceRequestAdapter` |
| `inception` | spec: `InceptionBodyFormat` |
| `meta` | spec: `MetaBodyFormat` |
| `minimaxi` | spec: `MinimaxiBodyFormat` |
| `mistral` | spec: `MistralBodyFormat` |
| `nipux` | spec: `NipuxBodyFormat` + `OpenAICompatibleReasoningAdapter` |
| `openai` | spec: `OpenAIBodyFormat` |
| `openai-responses` | spec: `OpenResponsesBodyFormat` + `OpenAIResponsesRequestAdapter` |
| `openresponses` | spec: `OpenResponsesBodyFormat` + `OpenResponsesRequestAdapter` |
| `openrouter` | spec: `OpenRouterBodyFormat` |
| `perplexity` | spec: `PerplexityBodyFormat` |
| `qwen` | spec: `QwenBodyFormat` |
| `sambanova` | spec: `SambaNovaBodyFormat` |
| `xai` | spec: `OpenAICompatibleBodyFormat` + `XAiMessageFormat` |
| `moonshot` | spec: `OpenAICompatibleBodyFormat` |
| `ollama` | spec: `OpenAICompatibleBodyFormat` |
| `openai-compatible` | spec: `OpenAICompatibleBodyFormat` |
| `together` | spec: `OpenAICompatibleBodyFormat` |

The full list is defined in `InferenceDriverRegistry::default()`.

Bundled embeddings drivers include: `openai`, `azure`, `cohere`, `gemini`, `jina`, `mistral`,
and `ollama`.

The bundled Decision registry contains `typesafe`, `basal`, `classifier-dev`, `clef`, `fastino`,
`jeff`, `laya`, `perplexity`, `respan`, and `subq`. Decision drivers
implement `CanProcessDecisionRequest` and are registered through
`DecisionDriverRegistry`; see
[Decision configuration and runtime](../decision/runtime#custom-drivers).


## Listening to Events

`InferenceRuntime`, `EmbeddingsRuntime`, and `DecisionRuntime` dispatch events
at key lifecycle points. You can listen for specific events or wiretap all of
them:

```php
<?php

use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Config\LLMConfig;
use Cognesy\Polyglot\Inference\Inference;
use Cognesy\Polyglot\Inference\InferenceRuntime;
use Cognesy\Polyglot\Inference\Events\InferenceDriverBuilt;

$runtime = InferenceRuntime::fromConfig(LLMConfig::fromPreset('openai'));

// Listen for a specific event
$runtime->onEvent(InferenceDriverBuilt::class, function (InferenceDriverBuilt $event) {
    echo "Driver built: " . $event->payload['driverClass'] . "\n";
});

// Or listen to all events for debugging
$runtime->wiretap(function ($event) {
    error_log(get_class($event));
});

$response = Inference::fromRuntime($runtime)
    ->withMessages(Messages::fromString('Hello!'))
    ->get();
```

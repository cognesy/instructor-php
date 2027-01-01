---
title: JSON Schema Responses
description: Request native schema-constrained JSON when the provider supports it.
---

JSON Schema mode takes structured output a step further by validating the response against a predefined schema. When the provider supports it natively, the schema is enforced at the API level, guaranteeing that the response matches the exact structure you defined.

## Basic Usage

Use `ResponseFormat::jsonSchema()` to create a response format with a schema definition. Polyglot forwards the schema directly to the provider:

```php
<?php

use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Inference;

$data = Inference::using('openai')
    ->with(
        messages: Messages::fromString('Return a city record as JSON.'),
        responseFormat: ResponseFormat::jsonSchema(
            schema: [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'country' => ['type' => 'string'],
                ],
                'required' => ['name', 'country'],
            ],
            name: 'city_record',
            strict: true,
        ),
    )
    ->asJsonData();

// $data is guaranteed to have 'name' and 'country' keys
echo "{$data['name']}, {$data['country']}\n";
```

## Using the Fluent API

You can also set the response format with the `withResponseFormat()` method, using the `ResponseFormat::jsonSchema()` factory:

```php
<?php

use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Inference;

$schema = [
    'type' => 'object',
    'properties' => [
        'title' => ['type' => 'string'],
        'author' => ['type' => 'string'],
        'year' => ['type' => 'integer'],
    ],
    'required' => ['title', 'author', 'year'],
];

$data = Inference::using('openai')
    ->withMessages(Messages::fromString('Return a book record for "1984" by George Orwell.'))
    ->withResponseFormat(ResponseFormat::jsonSchema(
        schema: $schema,
        name: 'book_record',
        strict: true,
    ))
    ->asJsonData();
```

## Complex Nested Schemas

JSON Schema mode shines when you need complex, nested data structures. The provider will enforce every level of the schema:

```php
<?php

use Cognesy\Messages\Messages;
use Cognesy\Polyglot\Inference\Data\ResponseFormat;
use Cognesy\Polyglot\Inference\Inference;

$schema = [
    'type' => 'object',
    'properties' => [
        'location' => [
            'type' => 'string',
            'description' => 'The city and country',
        ],
        'current_temperature' => [
            'type' => 'number',
            'description' => 'Current temperature in Celsius',
        ],
        'conditions' => [
            'type' => 'string',
            'description' => 'Current weather conditions',
        ],
        'forecast' => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'day' => ['type' => 'string'],
                    'high' => ['type' => 'number'],
                    'low' => ['type' => 'number'],
                    'conditions' => ['type' => 'string'],
                ],
                'required' => ['day', 'high', 'low', 'conditions'],
            ],
        ],
    ],
    'required' => ['location', 'current_temperature', 'conditions', 'forecast'],
];

$data = Inference::using('openai')
    ->with(
        messages: Messages::fromString('Provide a weather report for Paris, France.'),
        responseFormat: ResponseFormat::jsonSchema(
            schema: $schema,
            name: 'weather_report',
            strict: true,
        ),
    )
    ->asJsonData();

echo "Weather in {$data['location']}: {$data['conditions']}, {$data['current_temperature']}C\n";
foreach ($data['forecast'] as $day) {
    echo "  {$day['day']}: {$day['low']}C - {$day['high']}C, {$day['conditions']}\n";
}
```

## How Schema Validation Works

With JSON Schema mode, the validation pipeline depends on the provider:

1. The schema is sent to the provider as part of the API request.
2. The model structures its response to match the schema.
3. For providers with native support (like OpenAI), validation happens at the API level before the response is returned.
4. Polyglot forwards the native schema request. It does not emulate schema enforcement for providers that lack it.

When `strict` is set to `true`, the provider will reject any response that does not conform to the schema and retry internally. This gives you strong guarantees about the output structure.

OpenAI strict mode accepts only a subset of JSON Schema: every object must list all of its
properties in `required`, and nullability must be written as a `null` type (the OpenAPI-style
`nullable: true` keyword is ignored). For strict requests, the `openai` and `azure` drivers and the
Responses drivers (`openai-responses`, `openresponses`) rewrite the schema into that subset: every
property becomes required, and `nullable: true` becomes `type: [T, "null"]` (with `null` appended
to an `enum`). Optional PHP properties such as `?int $year = null` therefore come back as `null`
instead of an invented value.

The `anthropic` driver sends the schema as `output_config.format`. Anthropic accepts a smaller subset
of JSON Schema and refuses the rest, so the driver closes every object with
`additionalProperties: false`, writes `oneOf` as `anyOf` and `nullable: true` as a `null` type, and
moves constraints that Anthropic does not enforce (such as `minimum` or `maxLength`) into the
description, where the model can still read them. An `output_config` passed in the request options
is merged on top of it. Properties that are not `required` stay optional.

Other providers receive the schema unchanged.

## Provider Support

Provider support for JSON Schema varies significantly:

| Provider | JSON Schema Support |
|---|---|
| OpenAI (GPT-4 and newer) | Full native support with strict mode |
| Groq, Fireworks, and others | Varies -- check the exact `ModelCatalog` offering |
| Anthropic | Native structured outputs on recent models; the schema is rewritten into the supported subset |

You can query support programmatically:

```php
$status = ModelCatalog::discover()
    ->find($driver, $model)
    ->capabilities
    ->jsonSchema;
```

The catalog is optional; ordinary inference does not look up this status. When an exact catalog
record is composed into the runtime, an explicit `unsupported` fact rejects the request locally
and an unknown fact makes no assertion.

Polyglot never silently removes `response_format`. JSON Schema can be changed to
[JSON object mode](/modes/json) only when the exact record supports JSON Object and the caller has
set `allowLossyFallback: true` on `LLMConfig` (`allow_lossy_fallback` in framework connection
configuration). The adjustment is recorded on the effective request and emitted with
`InferenceRequested`. Otherwise the request fails explicitly; the Instructor layer can provide
higher-level retry and extraction strategies when that is the intended behavior.

## When to Use JSON Schema Mode

JSON Schema mode is ideal for:

- Applications requiring strictly typed data with guaranteed structure
- Integration with databases or APIs that expect specific field names and types
- Data extraction with complex, nested structures
- Ensuring consistent response formats across many requests
- Any situation where a malformed response would cause downstream failures

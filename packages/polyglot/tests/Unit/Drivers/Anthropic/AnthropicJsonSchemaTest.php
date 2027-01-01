<?php declare(strict_types=1);

use Cognesy\Polyglot\Inference\Drivers\Anthropic\AnthropicJsonSchema;

it('rewrites one keyword into the form that Anthropic accepts', function (array $schema, array $expected) {
    expect(AnthropicJsonSchema::normalize($schema))->toBe($expected);
})->with([
    'plain schema is unchanged' => [
        ['type' => 'string', 'description' => 'Name'],
        ['type' => 'string', 'description' => 'Name'],
    ],
    'vendor extensions are dropped' => [
        ['type' => 'string', 'x-title' => 'name', 'x-php-class' => 'App\\Name'],
        ['type' => 'string'],
    ],
    'object is closed' => [
        ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
        ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false],
    ],
    'empty properties are left out, because they would be encoded as a list' => [
        ['type' => 'object', 'properties' => []],
        ['type' => 'object', 'additionalProperties' => false],
    ],
    'an explicitly open object is left for the API to refuse' => [
        ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
    ],
    'nullable type' => [
        ['type' => 'string', 'nullable' => true, 'default' => null],
        ['type' => ['string', 'null'], 'default' => null],
    ],
    'nullable false' => [
        ['type' => 'string', 'nullable' => false],
        ['type' => 'string'],
    ],
    'nullable enum' => [
        ['type' => 'string', 'enum' => ['a', null], 'description' => 'Kind', 'default' => null, 'nullable' => true],
        ['anyOf' => [['type' => 'string', 'enum' => ['a']], ['type' => 'null']], 'description' => 'Kind', 'default' => null],
    ],
    'nullable reference' => [
        ['$ref' => '#/$defs/App.User', 'x-php-class' => 'App\\User', 'nullable' => true],
        ['anyOf' => [['$ref' => '#/$defs/App.User'], ['type' => 'null']]],
    ],
    'nullable union' => [
        ['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'nullable' => true],
        ['anyOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'null']]],
    ],
    'nullable value of any type' => [
        ['description' => 'Anything', 'nullable' => true],
        ['description' => 'Anything'],
    ],
    'oneOf' => [
        ['oneOf' => [['type' => 'string', 'x-title' => 'a'], ['type' => 'null']]],
        ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
    ],
    'unsupported constraints move to the description' => [
        ['type' => 'integer', 'description' => 'Age', 'minimum' => 0, 'maximum' => 120],
        ['type' => 'integer', 'description' => "Age\n\n{minimum: 0, maximum: 120}"],
    ],
    'supported minItems stays, a larger one moves' => [
        ['type' => 'array', 'items' => ['type' => 'array', 'minItems' => 1], 'minItems' => 2],
        ['type' => 'array', 'items' => ['type' => 'array', 'minItems' => 1], 'description' => '{minItems: 2}'],
    ],
    'unsupported format moves, a supported one stays' => [
        ['anyOf' => [['type' => 'string', 'format' => 'phone'], ['type' => 'string', 'format' => 'email']]],
        ['anyOf' => [['type' => 'string', 'description' => '{format: "phone"}'], ['type' => 'string', 'format' => 'email']]],
    ],
]);

it('keeps properties and values that are named like keywords', function () {
    $schema = [
        'type' => 'object',
        'properties' => [
            'nullable' => ['type' => 'boolean'],
            'x-title' => ['type' => 'string', 'enum' => ['minimum'], 'default' => 'minimum'],
        ],
        'required' => ['nullable'],
        'additionalProperties' => false,
    ];

    expect(AnthropicJsonSchema::normalize($schema))->toBe($schema);
});

it('rewrites nested objects, lists and definitions', function () {
    $normalized = AnthropicJsonSchema::normalize([
        '$defs' => ['App.Tag' => ['type' => 'object', 'x-title' => 'tag']],
        'type' => 'object',
        'properties' => [
            'tags' => ['type' => 'array', 'items' => ['allOf' => [['type' => 'object', 'x-title' => 'tag']]]],
        ],
    ]);

    expect($normalized['$defs']['App.Tag'])->toBe(['type' => 'object', 'additionalProperties' => false])
        ->and($normalized['properties']['tags']['items']['allOf'][0])
        ->toBe(['type' => 'object', 'additionalProperties' => false]);
});

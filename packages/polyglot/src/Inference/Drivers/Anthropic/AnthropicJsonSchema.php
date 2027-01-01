<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Anthropic;

/**
 * Rewrites a JSON Schema into the subset that Anthropic accepts for structured outputs.
 * Anthropic answers a schema outside that subset with HTTP 400:
 * https://platform.claude.com/docs/en/build-with-claude/structured-outputs/schema-rules
 *
 * A constraint that the API cannot enforce moves into the description, where the model still
 * reads it. Keywords that change what a schema means and have no equivalent, such as `not` or
 * an open `additionalProperties`, stay, so that the API names them instead of the answer
 * silently losing data.
 */
final class AnthropicJsonSchema
{
    private const NESTED_MAPS = ['properties', '$defs', 'definitions'];
    private const NESTED_LISTS = ['anyOf', 'allOf'];
    private const ANNOTATIONS = ['title', 'description', 'default'];
    private const UNENFORCED_CONSTRAINTS = [
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
    ];
    private const ENFORCED_MIN_ITEMS = [0, 1];
    private const ENFORCED_FORMATS = [
        'date-time', 'time', 'date', 'duration', 'email', 'hostname', 'uri', 'ipv4', 'ipv6', 'uuid',
    ];

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array {
        $schema = self::withoutVendorExtensions($schema);
        $schema = self::withAnyOfForOneOf($schema);
        $schema = self::withNormalizedChildren($schema);
        $schema = self::withClosedObject($schema);
        $schema = self::withDescribedConstraints($schema);

        return self::withExplicitNull($schema);
    }

    private static function withoutVendorExtensions(array $schema): array {
        return array_filter(
            $schema,
            static fn (string|int $keyword): bool => !str_starts_with((string) $keyword, 'x-'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private static function withAnyOfForOneOf(array $schema): array {
        if (!isset($schema['oneOf']) || isset($schema['anyOf'])) {
            return $schema;
        }
        $schema['anyOf'] = $schema['oneOf'];
        unset($schema['oneOf']);

        return $schema;
    }

    private static function withNormalizedChildren(array $schema): array {
        foreach ([...self::NESTED_MAPS, ...self::NESTED_LISTS] as $keyword) {
            $schema = match (is_array($schema[$keyword] ?? null)) {
                true => [...$schema, $keyword => array_map(self::normalizeChild(...), $schema[$keyword])],
                false => $schema,
            };
        }

        return match (is_array($schema['items'] ?? null)) {
            true => [...$schema, 'items' => self::normalizeChild($schema['items'])],
            false => $schema,
        };
    }

    private static function normalizeChild(mixed $child): mixed {
        return match (is_array($child)) {
            true => self::normalize($child),
            false => $child,
        };
    }

    private static function withClosedObject(array $schema): array {
        $isObject = in_array('object', (array) ($schema['type'] ?? []), true) || isset($schema['properties']);
        if (!$isObject) {
            return $schema;
        }
        // An empty PHP array would be encoded as a JSON list, which is no valid `properties`.
        if (($schema['properties'] ?? null) === []) {
            unset($schema['properties']);
        }

        return [...$schema, 'additionalProperties' => $schema['additionalProperties'] ?? false];
    }

    private static function withDescribedConstraints(array $schema): array {
        $unenforced = array_filter(
            $schema,
            self::isUnenforced(...),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($unenforced === []) {
            return $schema;
        }
        $constraints = implode(', ', array_map(
            static fn (string $keyword, mixed $value): string => "{$keyword}: " . json_encode($value, JSON_THROW_ON_ERROR),
            array_keys($unenforced),
            $unenforced,
        ));

        return [
            ...array_diff_key($schema, $unenforced),
            'description' => ltrim(($schema['description'] ?? '') . "\n\n{{$constraints}}"),
        ];
    }

    private static function isUnenforced(mixed $value, string|int $keyword): bool {
        return match ($keyword) {
            'minItems' => !in_array($value, self::ENFORCED_MIN_ITEMS, true),
            'format' => !in_array($value, self::ENFORCED_FORMATS, true),
            default => in_array($keyword, self::UNENFORCED_CONSTRAINTS, true),
        };
    }

    private static function withExplicitNull(array $schema): array {
        $isNullable = ($schema['nullable'] ?? null) === true;
        unset($schema['nullable']);

        return match (true) {
            !$isNullable => $schema,
            isset($schema['anyOf']) => [...$schema, 'anyOf' => [...$schema['anyOf'], ['type' => 'null']]],
            isset($schema['enum']), isset($schema['const']), isset($schema['allOf']), isset($schema['$ref'])
                => self::asNullBranch($schema),
            isset($schema['type']) => [
                ...$schema,
                'type' => array_values(array_unique([...(array) $schema['type'], 'null'])),
            ],
            default => $schema,
        };
    }

    private static function asNullBranch(array $schema): array {
        $annotations = array_intersect_key($schema, array_flip(self::ANNOTATIONS));
        $branch = array_diff_key($schema, $annotations);
        if (isset($branch['enum'])) {
            $branch['enum'] = array_values(array_filter($branch['enum'], static fn (mixed $value): bool => $value !== null));
        }

        return ['anyOf' => [$branch, ['type' => 'null']], ...$annotations];
    }
}

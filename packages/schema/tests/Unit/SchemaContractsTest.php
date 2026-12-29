<?php declare(strict_types=1);

use Cognesy\Schema\CallableSchemaFactory;
use Cognesy\Schema\Contracts\CanParseJsonSchema;
use Cognesy\Schema\Contracts\CanRenderJsonSchema;
use Cognesy\Schema\Data\ObjectRefSchema;
use Cognesy\Schema\Data\ObjectSchema;
use Cognesy\Schema\Data\Schema;
use Cognesy\Schema\JsonSchemaParser;
use Cognesy\Schema\Reflection\ClassInfo;
use Cognesy\Schema\Reflection\PropertyInfo;
use Cognesy\Schema\SchemaBuilder;
use Cognesy\Schema\SchemaFactory;
use Cognesy\Schema\TypeInfo;
use Cognesy\Utils\JsonSchema\JsonSchema;
use Symfony\Component\TypeInfo\Type;

it('uses injected renderer contract in schema factory', function () {
    $renderer = new class implements CanRenderJsonSchema {
        public function render(Schema $schema, ?callable $onObjectRef = null) : JsonSchema {
            return JsonSchema::document(['kind' => 'custom', 'name' => $schema->name()]);
        }
    };
    $factory = new SchemaFactory(schemaRenderer: $renderer);
    $schema = $factory->string('answer', 'The answer');

    expect($factory->toJsonSchema($schema))->toBe([
        'kind' => 'custom',
        'name' => 'answer',
    ]);
});

it('exposes parser and renderer contracts from schema factory', function () {
    $factory = new SchemaFactory();

    expect($factory->schemaParser())->toBeInstanceOf(CanParseJsonSchema::class);
    expect($factory->schemaRenderer())->toBeInstanceOf(CanRenderJsonSchema::class);
});

it('keeps parser compatibility via parse and fromJsonSchema methods', function () {
    $parser = new JsonSchemaParser();
    $json = [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'integer'],
        ],
        'required' => ['id'],
    ];

    $viaParse = SchemaFactory::withMetadata(
        $parser->parse(JsonSchema::fromArray($json)),
        name: 'Root',
        description: 'Root schema',
    );
    $viaLegacy = $parser->fromJsonSchema($json, 'Root', 'Root schema');

    expect($viaParse->toArray())->toBe($viaLegacy->toArray());
    expect(SchemaFactory::copyWithMetadata(
        $parser->parse(JsonSchema::fromArray($json)),
        name: 'Root',
        description: 'Root schema',
    ))->toEqual($viaParse);
});

it('can build schema from symfony type-info type', function () {
    $schema = (new SchemaFactory())->fromType(Type::int(), 'count', 'Counter value');

    expect($schema->name())->toBe('count');
    expect($schema->description())->toBe('Counter value');
    expect((string) TypeInfo::normalize($schema->type))->toBe((string) Type::int());
    expect((new SchemaFactory())->schemaForType(Type::int(), 'count', 'Counter value'))->toEqual($schema);
});

it('preserves object reference settings across the public conversion methods', function () {
    $object = new class {
        public \DateTimeImmutable $timestamp;
    };
    $classInfo = ClassInfo::fromString($object::class);
    $propertyInfo = $classInfo->getProperty('timestamp');
    $type = Type::object(\DateTimeImmutable::class);
    $inline = new SchemaFactory();
    $references = new SchemaFactory(useObjectReferences: true);

    expect($inline->fromType(type: $type))->toBeInstanceOf(ObjectSchema::class)
        ->and($references->fromType(type: $type))->toBeInstanceOf(ObjectRefSchema::class)
        ->and($inline->fromPropertyInfo(propertyInfo: $propertyInfo))->toBeInstanceOf(ObjectSchema::class)
        ->and($references->fromPropertyInfo(propertyInfo: $propertyInfo))->toBeInstanceOf(ObjectRefSchema::class)
        ->and($inline->fromClassInfo(classInfo: $classInfo)->properties['timestamp'])->toBeInstanceOf(ObjectSchema::class)
        ->and($references->fromClassInfo(classInfo: $classInfo)->properties['timestamp'])->toBeInstanceOf(ObjectRefSchema::class);

    foreach ([$inline, $references] as $factory) {
        expect($factory->schemaForType($type))->toEqual($factory->fromType($type))
            ->and($factory->schemaForPropertyInfo($propertyInfo))->toEqual($factory->fromPropertyInfo($propertyInfo))
            ->and($factory->schemaForClassInfo($classInfo))->toEqual($factory->fromClassInfo($classInfo));
    }
});

it('preserves legacy subclass overrides through the new factory and internal callers', function () {
    $factory = new class extends SchemaFactory {
        public function fromType(
            Type $type,
            string $name = '',
            string $description = '',
            bool $hasDefaultValue = true,
            mixed $defaultValue = 'override default',
        ) : Schema {
            return parent::fromType($type, 'custom type', $description, $hasDefaultValue, $defaultValue);
        }

        public function fromClassInfo(ClassInfo $classInfo) : ObjectSchema {
            return $this->object($classInfo->getClass(), 'custom class');
        }

        public function fromPropertyInfo(PropertyInfo $propertyInfo) : Schema {
            return $this->string('custom property');
        }
    };
    $fixture = new class {
        public string $value;
    };
    $classInfo = ClassInfo::fromString($fixture::class);
    $reflected = $factory->schemaForClassInfo($classInfo);
    $builder = new SchemaBuilder('Example', schemaFactory: $factory);
    $collection = $builder->collection('items', Type::string())->properties()['items'];
    $callable = (new CallableSchemaFactory($factory))->fromCallable(static fn(string $value): string => $value);

    expect($reflected->name())->toBe('custom class')
        ->and($reflected->getPropertySchema('value')->name())->toBe('custom property')
        ->and($collection->nestedItemSchema->name())->toBe('custom type')
        ->and($collection->nestedItemSchema->defaultValue())->toBe('override default')
        ->and($callable->getPropertySchema('value')->name())->toBe('custom type')
        ->and($callable->getPropertySchema('value')->hasDefaultValue())->toBeFalse();
});

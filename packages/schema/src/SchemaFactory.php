<?php declare(strict_types=1);

namespace Cognesy\Schema;

use Cognesy\Schema\Contracts\CanParseJsonSchema;
use Cognesy\Schema\Contracts\CanRenderJsonSchema;
use Cognesy\Schema\Contracts\CanProvideSchema;
use Cognesy\Schema\Data\ArrayShapeSchema;
use Cognesy\Schema\Data\ArraySchema;
use Cognesy\Schema\Data\CollectionSchema;
use Cognesy\Schema\Data\EnumSchema;
use Cognesy\Schema\Data\ObjectRefSchema;
use Cognesy\Schema\Data\ObjectSchema;
use Cognesy\Schema\Data\ScalarSchema;
use Cognesy\Schema\Data\Schema;
use Cognesy\Schema\Exceptions\SchemaMappingException;
use Cognesy\Schema\Reflection\ClassInfo;
use Cognesy\Schema\Reflection\PropertyInfo;
use Cognesy\Utils\JsonSchema\Contracts\CanProvideJsonSchema;
use Cognesy\Utils\JsonSchema\JsonSchema;
use Symfony\Component\TypeInfo\Type;

class SchemaFactory
{
    /**
     * Reflecting a class into a Schema is ~70x more expensive than a cache hit, but the
     * caches used to be per-instance while callers build a fresh factory per request (see
     * StructuredOutputSchemaRenderer), so the same class was re-reflected every time. The
     * caches are keyed by scope so factories only share entries when their schema-affecting
     * configuration matches; see makeCacheScope().
     *
     * @var array<string, array<string, Schema>>
     */
    private static array $sharedSchemaCache = [];

    /** @var array<string, array<string, Schema>> */
    private static array $sharedPropertyCache = [];

    /** @var array<class-string, int> */
    private array $inlineObjectExpansionDepth = [];
    private CanParseJsonSchema $schemaConverter;
    private CanRenderJsonSchema $schemaRenderer;
    private readonly string $cacheScope;

    public function __construct(
        private bool $useObjectReferences = false,
        ?CanParseJsonSchema $schemaConverter = null,
        ?CanRenderJsonSchema $schemaRenderer = null,
    ) {
        $this->schemaConverter = $schemaConverter ?? new JsonSchemaParser();
        $this->schemaRenderer = $schemaRenderer ?? new JsonSchemaRenderer();
        $this->cacheScope = $this->makeCacheScope();
    }

    /**
     * Identity of everything that can change the Schema objects this factory caches.
     *
     * Only useObjectReferences qualifies: it selects ObjectRefSchema over an inline
     * ObjectSchema for nested properties. Neither collaborator belongs here, and adding
     * one would needlessly stop custom-configured factories from sharing entries:
     * - schemaRenderer is used only by render()/toArray(), never by makeSchema().
     * - schemaConverter is used only on the CanProvideJsonSchema branch of schema(),
     *   which returns before the cache is consulted, so its configuration (including
     *   JsonSchemaParser's default tool name/description) never reaches a cached value.
     */
    private function makeCacheScope(): string {
        return $this->useObjectReferences ? 'refs:1' : 'refs:0';
    }

    /**
     * makeObjectSchema() truncates an object once it has been expanded twice, so a schema
     * built mid-recursion differs from the same schema built at the top level. With the old
     * per-request factory that difference was re-derived every time; a process-wide cache
     * would let whichever traversal ran first win forever. Including the live expansion
     * state in the key keeps entries comparable. It is the empty string for every top-level
     * lookup, which is the common case.
     */
    private function expansionKey(): string {
        if ($this->inlineObjectExpansionDepth === []) {
            return '';
        }

        $parts = [];
        foreach ($this->inlineObjectExpansionDepth as $className => $depth) {
            $parts[] = $className . ':' . $depth;
        }

        return '|@' . implode(',', $parts);
    }

    /**
     * Drops the process-wide schema caches. Intended for long-running workers and test
     * isolation, where stale reflection between runs would otherwise be observable.
     */
    public static function flushCache(): void {
        self::$sharedSchemaCache = [];
        self::$sharedPropertyCache = [];
    }

    public static function default() : self {
        return new self();
    }

    /** Compatibility entry point for callers using the original static name. */
    // nosemgrep: qa.semgrep.global-method-convention-withxxx-must-be-instance
    public static function withMetadata(Schema $schema, ?string $name = null, ?string $description = null) : Schema {
        return self::copyWithMetadata($schema, $name, $description);
    }

    public static function copyWithMetadata(Schema $schema, ?string $name = null, ?string $description = null) : Schema {
        $resolvedName = $name ?? $schema->name;
        $resolvedDescription = $description ?? $schema->description;
        $resolvedNullable = $schema->nullable;
        $resolvedHasDefaultValue = $schema->hasDefaultValue;
        $resolvedDefaultValue = $schema->defaultValue;

        return match (true) {
            $schema instanceof ObjectSchema => new ObjectSchema(
                type: $schema->type,
                name: $resolvedName,
                description: $resolvedDescription,
                properties: $schema->properties,
                required: $schema->required,
                nullable: $resolvedNullable,
                hasDefaultValue: $resolvedHasDefaultValue,
                defaultValue: $resolvedDefaultValue,
            ),
            $schema instanceof ArrayShapeSchema => new ArrayShapeSchema(
                type: $schema->type,
                name: $resolvedName,
                description: $resolvedDescription,
                properties: $schema->properties,
                required: $schema->required,
                nullable: $resolvedNullable,
                hasDefaultValue: $resolvedHasDefaultValue,
                defaultValue: $resolvedDefaultValue,
            ),
            $schema instanceof CollectionSchema => new CollectionSchema(
                type: $schema->type,
                name: $resolvedName,
                description: $resolvedDescription,
                nestedItemSchema: $schema->nestedItemSchema,
                nullable: $resolvedNullable,
                hasDefaultValue: $resolvedHasDefaultValue,
                defaultValue: $resolvedDefaultValue,
            ),
            default => new ($schema::class)(
                $schema->type,
                $resolvedName,
                $resolvedDescription,
                $schema->enumValues,
                $resolvedNullable,
                $resolvedHasDefaultValue,
                $resolvedDefaultValue,
            ),
        };
    }

    public function schema(mixed $anyType) : Schema
    {
        if ($anyType instanceof Schema) {
            return $anyType;
        }

        if ($anyType instanceof CanProvideSchema) {
            return $anyType->toSchema();
        }

        if ($anyType instanceof CanProvideJsonSchema) {
            return $this->schemaConverter->parse(JsonSchema::fromArray($anyType->toJsonSchema()));
        }

        $sourceType = match (true) {
            $anyType instanceof Type => $anyType,
            is_string($anyType) => TypeInfo::fromTypeName($anyType, normalize: false),
            default => TypeInfo::fromValue($anyType),
        };
        $nullable = $sourceType->isNullable();
        $type = TypeInfo::normalize($sourceType);

        $cacheKey = TypeInfo::cacheKey($type) . '|nullable:' . ($nullable ? '1' : '0') . $this->expansionKey();
        if (!isset(self::$sharedSchemaCache[$this->cacheScope][$cacheKey])) {
            self::$sharedSchemaCache[$this->cacheScope][$cacheKey] = $this->makeSchema($type, nullable: $nullable);
        }

        return self::$sharedSchemaCache[$this->cacheScope][$cacheKey];
    }

    /**
     * @param array<string|int>|null $enumValues
     */
    public function propertySchema(
        Type $type,
        string $name,
        string $description,
        ?array $enumValues = null,
        ?bool $nullable = null,
        bool $hasDefaultValue = false,
        mixed $defaultValue = null,
    ) : Schema {
        return $this->makePropertySchema(
            type: $type,
            name: $name,
            description: $description,
            enumValues: $enumValues,
            nullable: $nullable,
            hasDefaultValue: $hasDefaultValue,
            defaultValue: $defaultValue,
        );
    }

    public function schemaParser() : CanParseJsonSchema {
        return $this->schemaConverter;
    }

    public function schemaRenderer() : CanRenderJsonSchema {
        return $this->schemaRenderer;
    }

    /**
     * @param callable(string):void|null $onObjectRef
     * @return array<string,mixed>
     */
    public function toJsonSchema(Schema $schema, ?callable $onObjectRef = null) : array {
        return $this->schemaRenderer->render($schema, $onObjectRef)->toArray();
    }

    /**
     * @param callable(string):void|null $onObjectRef
     */
    public function renderJsonSchema(Schema $schema, ?callable $onObjectRef = null) : JsonSchema {
        return $this->schemaRenderer->render($schema, $onObjectRef);
    }

    public function schemaForType(
        Type $type,
        string $name = '',
        string $description = '',
        bool $hasDefaultValue = false,
        mixed $defaultValue = null,
    ) : Schema {
        // Preserve the arguments supplied to overrides, including their optional defaults.
        return $this->fromType(...func_get_args());
    }

    /** Compatibility entry point that also serves as the existing subclass hook. */
    // nosemgrep: qa.semgrep.global-method-convention-fromxxx-must-be-static
    public function fromType(
        Type $type,
        string $name = '',
        string $description = '',
        bool $hasDefaultValue = false,
        mixed $defaultValue = null,
    ) : Schema {
        return $this->makePropertySchema(
            type: $type,
            name: $name,
            description: $description,
            nullable: $type->isNullable(),
            hasDefaultValue: $hasDefaultValue,
            defaultValue: $defaultValue,
        );
    }

    public function string(string $name = '', string $description = '') : ScalarSchema {
        return new ScalarSchema(Type::string(), $name, $description);
    }

    public function int(string $name = '', string $description = '') : ScalarSchema {
        return new ScalarSchema(Type::int(), $name, $description);
    }

    public function float(string $name = '', string $description = '') : ScalarSchema {
        return new ScalarSchema(Type::float(), $name, $description);
    }

    public function bool(string $name = '', string $description = '') : ScalarSchema {
        return new ScalarSchema(Type::bool(), $name, $description);
    }

    public function array(string $name = '', string $description = '') : ArraySchema {
        return new ArraySchema(Type::array(), $name, $description);
    }

    /**
     * @param class-string $class
     * @param array<string, Schema> $properties
     * @param array<string> $required
     */
    public function object(string $class, string $name = '', string $description = '', array $properties = [], array $required = []) : ObjectSchema {
        $classInfo = ClassInfo::fromString($class);
        $resolvedProperties = $properties !== [] ? $properties : $this->getPropertySchemas($classInfo);
        $resolvedRequired = $required !== [] ? $required : $classInfo->getRequiredProperties();

        return new ObjectSchema(
            Type::object($class),
            $name !== '' ? $name : $classInfo->getClass(),
            $description !== '' ? $description : $classInfo->getClassDescription(),
            $resolvedProperties,
            $resolvedRequired,
        );
    }

    /**
     * @param class-string $class
     */
    public function enum(string $class, string $name = '', string $description = '') : EnumSchema {
        return new EnumSchema(
            Type::enum($class),
            $name,
            $description,
            TypeInfo::enumValues(Type::enum($class)),
        );
    }

    public function collection(string $nestedType, string $name = '', string $description = '', ?Schema $nestedTypeSchema = null) : CollectionSchema {
        $nestedTypeInfo = TypeInfo::fromTypeName($nestedType);
        $nestedSchema = $nestedTypeSchema ?? $this->makeSchema($nestedTypeInfo);

        return new CollectionSchema(
            Type::list($nestedTypeInfo),
            $name,
            $description,
            $nestedSchema,
        );
    }

    public function schemaForClassInfo(ClassInfo $classInfo) : ObjectSchema {
        return $this->fromClassInfo($classInfo);
    }

    /** Compatibility entry point that also serves as the existing subclass hook. */
    // nosemgrep: qa.semgrep.global-method-convention-fromxxx-must-be-static
    public function fromClassInfo(ClassInfo $classInfo) : ObjectSchema {
        return $this->makeClassInfoSchema($classInfo);
    }

    public function schemaForPropertyInfo(PropertyInfo $propertyInfo) : Schema {
        return $this->fromPropertyInfo($propertyInfo);
    }

    /** Compatibility entry point that also serves as the existing subclass hook. */
    // nosemgrep: qa.semgrep.global-method-convention-fromxxx-must-be-static
    public function fromPropertyInfo(PropertyInfo $propertyInfo) : Schema {
        return $this->makePropertyInfoSchema($propertyInfo);
    }

    // INTERNALS //////////////////////////////////////////////////////////////////////////////

    private function makeClassInfoSchema(ClassInfo $classInfo) : ObjectSchema {
        return new ObjectSchema(
            Type::object($classInfo->getClass()),
            $classInfo->getClass(),
            $classInfo->getClassDescription(),
            $this->getPropertySchemas($classInfo),
            $classInfo->getRequiredProperties(),
        );
    }

    private function makePropertyInfoSchema(PropertyInfo $propertyInfo) : Schema {
        return $this->makePropertySchema(
            $propertyInfo->getType(),
            $propertyInfo->getName(),
            $propertyInfo->getDescription(),
            nullable: $propertyInfo->isNullable(),
            hasDefaultValue: $propertyInfo->hasDefaultValue(),
            defaultValue: $propertyInfo->defaultValue(),
        );
    }

    /** @return array<string, Schema> */
    private function getPropertySchemas(ClassInfo $classInfo) : array {
        $propertySchemas = [];
        foreach ($classInfo->getProperties() as $propertyName => $propertyInfo) {
            if (!$propertyInfo->isDeserializable()) {
                continue;
            }

            $cacheKey = $propertyInfo->getClass() . '::' . $propertyName . $this->expansionKey();
            if (!isset(self::$sharedPropertyCache[$this->cacheScope][$cacheKey])) {
                self::$sharedPropertyCache[$this->cacheScope][$cacheKey] = $this->schemaForPropertyInfo($propertyInfo);
            }

            $propertySchemas[$propertyName] = self::$sharedPropertyCache[$this->cacheScope][$cacheKey];
        }

        return $propertySchemas;
    }

    private function makeSchema(Type $type, bool $nullable = false) : Schema {
        $type = TypeInfo::normalize($type);
        $className = TypeInfo::className($type);

        return match (true) {
            TypeInfo::isCollection($type) => new CollectionSchema(
                type: $type,
                name: '',
                description: '',
                nestedItemSchema: $this->makeNestedItemSchema(
                    TypeInfo::collectionValueType($type) ?? Type::mixed(),
                    'item',
                    'Correctly extract items of type: ' . TypeInfo::shortName(TypeInfo::collectionValueType($type) ?? Type::mixed()),
                ),
                nullable: $nullable,
            ),
            TypeInfo::isObject($type) && !TypeInfo::isEnum($type) => $this->makeObjectSchema(
                $type,
                name: $className !== null ? TypeInfo::shortName($type) : 'object',
                description: $this->classDescription($className),
                allowReference: false,
                nullable: $nullable,
            ),
            TypeInfo::isEnum($type) => new EnumSchema(
                type: $type,
                name: $className ?? '',
                description: $this->classDescription($className),
                enumValues: TypeInfo::enumValues($type),
                nullable: $nullable,
            ),
            TypeInfo::isArray($type) => new ArraySchema($type, nullable: $nullable),
            TypeInfo::isScalar($type) => new ScalarSchema($type, 'value', 'Correctly extracted value', nullable: $nullable),
            TypeInfo::isMixed($type) => new Schema($type, 'value', 'Correctly extracted value', nullable: $nullable),
            default => throw SchemaMappingException::unknownSchemaType((string) $type),
        };
    }

    /**
     * @param array<string|int>|null $enumValues
     */
    private function makePropertySchema(
        Type $type,
        string $name,
        string $description,
        ?array $enumValues = null,
        ?bool $nullable = null,
        bool $hasDefaultValue = false,
        mixed $defaultValue = null,
    ) : Schema {
        $resolvedNullable = $nullable ?? $type->isNullable();
        $type = TypeInfo::normalize($type);

        return match (true) {
            TypeInfo::isCollection($type) => new CollectionSchema(
                $type,
                $name,
                $description,
                $this->makeNestedItemSchema(
                    TypeInfo::collectionValueType($type) ?? Type::mixed(),
                    'item',
                    'Correctly extract items of type: ' . TypeInfo::shortName(TypeInfo::collectionValueType($type) ?? Type::mixed()),
                ),
                nullable: $resolvedNullable,
                hasDefaultValue: $hasDefaultValue,
                defaultValue: $defaultValue,
            ),
            TypeInfo::isEnum($type) => new EnumSchema(
                $type,
                $name,
                $description,
                $enumValues ?? TypeInfo::enumValues($type),
                $resolvedNullable,
                $hasDefaultValue,
                $defaultValue,
            ),
            TypeInfo::isObject($type) => $this->makeObjectSchema(
                $type,
                $name,
                $description,
                allowReference: true,
                nullable: $resolvedNullable,
                hasDefaultValue: $hasDefaultValue,
                defaultValue: $defaultValue,
            ),
            TypeInfo::isScalar($type) => new ScalarSchema(
                $type,
                $name,
                $description,
                $enumValues,
                $resolvedNullable,
                $hasDefaultValue,
                $defaultValue,
            ),
            TypeInfo::isArray($type) => new ArraySchema($type, $name, $description, nullable: $resolvedNullable, hasDefaultValue: $hasDefaultValue, defaultValue: $defaultValue),
            TypeInfo::isMixed($type) => new Schema($type, $name, $description, nullable: $resolvedNullable, hasDefaultValue: $hasDefaultValue, defaultValue: $defaultValue),
            default => throw SchemaMappingException::unknownSchemaType((string) $type),
        };
    }

    private function makeObjectSchema(
        Type $type,
        string $name,
        string $description,
        bool $allowReference,
        bool $nullable = false,
        bool $hasDefaultValue = false,
        mixed $defaultValue = null,
    ) : Schema {
        if ($this->useObjectReferences && $allowReference) {
            return new ObjectRefSchema(
                $type,
                $name,
                $description,
                nullable: $nullable,
                hasDefaultValue: $hasDefaultValue,
                defaultValue: $defaultValue,
            );
        }

        $className = TypeInfo::className($type);
        if ($className === null || !class_exists($className)) {
            return new ObjectSchema(
                $type,
                $name,
                $description,
                [],
                [],
                nullable: $nullable,
                hasDefaultValue: $hasDefaultValue,
                defaultValue: $defaultValue,
            );
        }

        $depth = $this->inlineObjectExpansionDepth[$className] ?? 0;
        if ($depth >= 2) {
            return new ObjectSchema(
                $type,
                $name,
                $description,
                [],
                [],
                nullable: $nullable,
                hasDefaultValue: $hasDefaultValue,
                defaultValue: $defaultValue,
            );
        }

        $this->inlineObjectExpansionDepth[$className] = $depth + 1;
        try {
            $classInfo = ClassInfo::fromString($className);
            return new ObjectSchema(
                $type,
                $name,
                $description,
                $this->getPropertySchemas($classInfo),
                $classInfo->getRequiredProperties(),
                nullable: $nullable,
                hasDefaultValue: $hasDefaultValue,
                defaultValue: $defaultValue,
            );
        } finally {
            if ($depth === 0) {
                unset($this->inlineObjectExpansionDepth[$className]);
            } else {
                $this->inlineObjectExpansionDepth[$className] = $depth;
            }
        }
    }

    private function makeNestedItemSchema(Type $type, string $name, string $description) : Schema {
        $type = TypeInfo::normalize($type);
        if ($type instanceof \Symfony\Component\TypeInfo\Type\CollectionType || $type->isIdentifiedBy(\Symfony\Component\TypeInfo\TypeIdentifier::ARRAY)) {
            throw SchemaMappingException::invalidCollectionNestedType((string) $type);
        }

        return match (true) {
            TypeInfo::isObject($type) => $this->makeObjectSchema($type, $name, $description, allowReference: true),
            TypeInfo::isEnum($type) => new EnumSchema($type, $name, $description, TypeInfo::enumValues($type)),
            TypeInfo::isScalar($type) => new ScalarSchema($type, $name, $description),
            TypeInfo::isMixed($type) => new Schema($type, $name, $description),
            default => throw SchemaMappingException::unknownSchemaType((string) $type),
        };
    }

    private function classDescription(?string $className) : string {
        if ($className === null || !class_exists($className)) {
            return '';
        }

        return ClassInfo::fromString($className)->getClassDescription();
    }
}

<?php declare(strict_types=1);

namespace Cognesy\Instructor\Data;

use Cognesy\Polyglot\Inference\Data\ToolDefinitions;

final readonly class SchemaRendering
{
    public function __construct(
        private array $jsonSchema,
        private ToolDefinitions $toolDefinitions,
    ) {}

    public function jsonSchema() : array {
        return $this->jsonSchema;
    }

    /**
     * The JSON Schema with the `$defs` that its references need. Tool parameters always carry
     * them, and a response format, which has no other place for them, needs the same document.
     */
    public function selfContainedJsonSchema() : array {
        $tool = $this->toolDefinitions->all()[0] ?? null;

        return $tool?->parameters() ?? $this->jsonSchema;
    }

    public function toolDefinitions() : ToolDefinitions {
        return $this->toolDefinitions;
    }
}

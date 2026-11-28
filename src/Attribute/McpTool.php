<?php

namespace Alcedo\Rml\McpServer\Attribute;

use Alcedo\Rml\McpServer\Contract\AnnotationsAwareClass;
use Alcedo\Rml\McpServer\Contract\IconsAwareClass;
use Alcedo\Rml\McpServer\Contract\MetaAwareClass;
use Alcedo\Rml\McpServer\Contract\SchemaAwareClass;
use Alcedo\Rml\McpServer\Exception\ValidationException;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Model\ReservedMetaTrait;
use Alcedo\Rml\McpServer\Result\Tool\ToolAnnotations;
use Alcedo\Rml\McpServer\Validator\IconsValidator;
use Alcedo\Rml\McpServer\Validator\NameValidator;
use Alcedo\Rml\McpServer\Validator\SchemaValidator;
use Attribute;
use JsonSerializable;

/**
 * Declares a class as an MCP tool, as defined by the MCP specification.
 * The attribute is repeatable, so a single class may expose several tools,
 * each bound to one of its methods.
 *
 * Also doubles as the descriptor exposed in a "tools/list" result: it
 * carries every field the MCP specification's `Tool` schema defines
 * (`inputSchema`, `outputSchema`, `annotations`, `icons`, `_meta`), in
 * addition to the attribute's own `method` property, which is never part
 * of the wire representation.
 *
 * The constructor validates that the name matches the pattern expected by
 * function-calling APIs, that the input schema (defaulting to an empty
 * JSON Schema object when not given) is a JSON Schema object, and that
 * every icon is an {@see Icon} instance.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class McpTool implements JsonSerializable
{
    use ReservedMetaTrait;

    /**
     * @var array The tool's own `_meta` bag, with the `com.alcedo-rml/` reserved
     *             namespace already stripped -- see the constructor's own docblock.
     */
    public readonly array $meta;

    /**
     * Constructor method.
     *
     * @param string $name The tool's programmatic identifier, exposed to the model.
     * @param string|null $title A human-readable display name for the tool.
     * @param string|null $description A human-readable description of what the tool does.
     * @param string $method The name of the class method that implements the tool.
     * @param array $inputSchema A JSON Schema object defining the tool's expected arguments.
     *                           Defaults to the minimal `{"type": "object"}` schema when not given.
     * @param array|null $outputSchema An optional JSON Schema object defining the structure of the
     *                                 tool's structured output.
     * @param ToolAnnotations|null $annotations Optional additional hints describing the tool's behavior.
     * @param Icon[] $icons Icons representing the tool.
     * @param array $meta The tool's own `_meta` bag, included in the serialized output when
     *                     non-empty. The `com.alcedo-rml/` reserved namespace (see {@see
     *                     ReservedMetaTrait}) is stripped here, once, regardless of how this
     *                     descriptor was built -- both directly (this constructor) and via
     *                     {@see self::fromClass()} (which otherwise has no other chance to
     *                     protect a descriptor assembled some other way, e.g. by a {@see
     *                     \Alcedo\Rml\McpServer\Repository\ToolsContainer} implementation
     *                     that calls this constructor directly with meta from its own source,
     *                     not from a {@see MetaAwareClass}) -- so a tool cannot forge an entry
     *                     under a key this package owns the meaning of (e.g.
     *                     `com.alcedo-rml/rateLimit`) through either path.
     *
     * @throws ValidationException If the name is invalid, the input schema is not a JSON Schema
     *                                  object, or an icon is not an Icon instance.
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $title = null,
        public readonly ?string $description = null,
        public readonly string $method = '__invoke',
        public readonly array $inputSchema = [],
        public readonly ?array $outputSchema = null,
        public readonly ?ToolAnnotations $annotations = null,
        public readonly array $icons = [],
        array $meta = []
    ) {
        (new NameValidator())->validate($this->name, 'tool name');
        (new SchemaValidator())->validate($this->inputSchema);
        (new IconsValidator())->validate($this->icons);
        $this->meta = self::withoutReservedMetaKeys($meta);
    }

    /**
     * Builds a tool descriptor for the given class, pulling its `inputSchema`, `outputSchema`,
     * `annotations`, `icons` and `_meta` from the respective `*AwareClass` contracts the class
     * implements, falling back to the defaults when it does not. This is the natural counterpart
     * to reading the `#[McpTool]` attribute itself off the class via reflection: having resolved
     * the attribute's `name`/`title`/`description`/`method`, a container can call this method to
     * resolve the rest of the descriptor from the same class.
     *
     * @param class-string $class The tool's implementation class.
     * @param string $name The tool's programmatic identifier, exposed to the model.
     * @param string|null $title A human-readable display name for the tool.
     * @param string|null $description A human-readable description of what the tool does.
     * @param string $method The name of the class method that implements the tool.
     *
     * @return self
     *
     * @throws ValidationException If the name is invalid, the resolved input schema is not a
     *                                  JSON Schema object, or a resolved icon is not an Icon instance.
     */
    public static function fromClass(
        string $class,
        string $name,
        ?string $title = null,
        ?string $description = null,
        string $method = '__invoke'
    ): self {
        return new self(
            name: $name,
            title: $title,
            description: $description,
            method: $method,
            inputSchema: self::resolveInputSchema($class),
            outputSchema: self::resolveOutputSchema($class),
            annotations: self::resolveToolAnnotations($class),
            icons: self::resolveIcons($class),
            meta: self::resolveMeta($class)
        );
    }

    /**
     * @param class-string $class The tool's implementation class.
     *
     * @return array The class's {@see SchemaAwareClass::getInputSchema()} when implemented,
     *               or an empty array (resolved to the default schema by the constructor) otherwise.
     */
    private static function resolveInputSchema(string $class): array
    {
        return is_subclass_of($class, SchemaAwareClass::class) ? $class::getInputSchema() : [];
    }

    /**
     * @param class-string $class The tool's implementation class.
     *
     * @return array|null The class's {@see SchemaAwareClass::getOutputSchema()} when implemented
     *                     and non-empty, or null (no output schema) otherwise.
     */
    private static function resolveOutputSchema(string $class): ?array
    {
        if (!is_subclass_of($class, SchemaAwareClass::class)) {
            return null;
        }

        return $class::getOutputSchema() ?: null;
    }

    /**
     * Resolves the class's {@see AnnotationsAwareClass::getAnnotations()}, when implemented, to a
     * {@see ToolAnnotations} instance. The contract is generic — shared by every primitive that can
     * expose MCP annotations, not just tools — so a class that returns a different concrete
     * annotations type (e.g. the content/resource {@see \Alcedo\Rml\McpServer\Model\Annotations})
     * is treated as not providing tool annotations, rather than assigned to the wrong shape.
     *
     * @param class-string $class The tool's implementation class.
     *
     * @return ToolAnnotations|null
     */
    private static function resolveToolAnnotations(string $class): ?ToolAnnotations
    {
        if (!is_subclass_of($class, AnnotationsAwareClass::class)) {
            return null;
        }

        $annotations = $class::getAnnotations();

        return $annotations instanceof ToolAnnotations ? $annotations : null;
    }

    /**
     * @param class-string $class The tool's implementation class.
     *
     * @return Icon[] The class's {@see IconsAwareClass::getIcons()} when implemented, or an
     *                empty array otherwise.
     */
    private static function resolveIcons(string $class): array
    {
        return is_subclass_of($class, IconsAwareClass::class) ? $class::getIcons() : [];
    }

    /**
     * The constructor itself strips the `com.alcedo-rml/` reserved namespace from
     * whatever `$meta` it is given (see its own docblock), so this method does not
     * need to -- and deliberately does not duplicate that filtering here, to avoid
     * the two copies drifting (e.g. if the namespace match ever needed to change).
     *
     * @param class-string $class The tool's implementation class.
     *
     * @return array The class's {@see MetaAwareClass::getMeta()} when implemented, or an
     *               empty array otherwise.
     */
    private static function resolveMeta(string $class): array
    {
        return is_subclass_of($class, MetaAwareClass::class) ? $class::getMeta() : [];
    }

    /**
     * @return array The tool declaration as an associative array, including the internal `method`
     *               property (unlike {@see self::jsonSerialize()}, which is the MCP wire representation).
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->resolvedInputSchema(),
            'outputSchema' => $this->outputSchema,
            'annotations' => $this->annotations,
            'icons' => $this->icons,
            'meta' => $this->meta,
            'method' => $this->method,
        ];
    }

    /**
     * Serializes the tool into its MCP wire representation ("Tool" in the specification),
     * omitting unset optional fields and never exposing the internal `method` property.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['name' => $this->name];
        if ($this->title !== null) {
            $return['title'] = $this->title;
        }
        if ($this->description !== null) {
            $return['description'] = $this->description;
        }
        $return['inputSchema'] = $this->resolvedInputSchema();
        if ($this->outputSchema !== null) {
            $return['outputSchema'] = $this->outputSchema;
        }
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }
        if ($this->icons !== []) {
            $return['icons'] = $this->icons;
        }
        if ($this->meta !== []) {
            $return['_meta'] = $this->meta;
        }

        return $return;
    }

    /**
     * @return array The input schema given to the constructor, or the minimal
     *               `{"type": "object"}` schema when none was given.
     */
    private function resolvedInputSchema(): array
    {
        return $this->inputSchema === [] ? ['type' => 'object'] : $this->inputSchema;
    }
}

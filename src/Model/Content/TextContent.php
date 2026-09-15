<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;

/**
 * A text content block, as defined by the MCP specification.
 */
readonly class TextContent implements ContentBlock
{
    /**
     * Constructor method.
     *
     * @param string $text The text content.
     * @param Annotations|null $annotations Optional hints describing how the content should be used.
     */
    public function __construct(
        private string $text,
        private ?Annotations $annotations = null,
        private array $meta = []
    ) {
        // ...
    }

    /**
     * The MCP content type discriminator.
     *
     * @return string
     */
    public function type(): string
    {
        return 'text';
    }

    /**
     * The text payload as validation parameters. When the text holds a JSON
     * object or array it is decoded and returned as-is, so it can be checked
     * against a structured output schema; otherwise the raw string is exposed
     * under the "text" key.
     *
     * @return array
     */
    public function outputParameters(): array
    {
        $decoded = json_decode($this->text, true);

        return array_filter(
            is_array($decoded) ? $decoded : ['text' => $this->text, 'meta' => $this->meta],
            static fn (mixed $value): bool => $value !== null && $value !== []
        );
    }

    /**
     * Serializes the content into its MCP wire representation, omitting unset optional fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = ['type' => $this->type(), 'text' => $this->text, 'meta' => $this->meta];
        if ($this->annotations !== null) {
            $return['annotations'] = $this->annotations;
        }

        return array_filter($return, static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    public static function build(
        string $messageTemplate,
        array $arguments,
        ?Annotations $annotations = null
    ): ContentBlock {
        $search = [];
        $replace = [];
        foreach ($arguments as $name => $argument) {
            if ($name === 'meta') {
                continue;
            }
            $search[] = '{'.$name.'}';
            $replace[] = addslashes($argument);
        }
        $message = stripslashes(str_replace($search, $replace, $messageTemplate));

        return new TextContent($message, $annotations, $arguments['meta'] ?? []);
    }
}

<?php

namespace Alcedo\Rml\McpServer\Model\Content;

use Alcedo\Rml\McpServer\Model\Annotations;

trait DataMimeTypeBuilderTrait
{
    public static function build(
        string $messageTemplate,
        array $arguments,
        ?Annotations $annotations = null
    ): self {
        $data = json_decode($messageTemplate, true);
        if (array_key_exists('meta', $arguments)) {
            $data['meta'] = $arguments['meta'];
        }
        if (array_key_exists('data', $arguments)) {
            $data['data'] = $arguments['data'];
        }
        if (array_key_exists('mimeType', $arguments)) {
            $data['mimeType'] = $arguments['mimeType'];
        }
        if (empty($data['data']) || empty($data['mimeType'])) {
            throw new \InvalidArgumentException('No data or mime type'); // TODO Replace with own exception
        }
        if (empty($data['meta'])) {
            $data['meta'] = [];
        }

        return new self($data['data'], $data['mimeType'], $annotations, $data['meta']);
    }
}

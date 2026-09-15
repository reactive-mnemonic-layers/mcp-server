<?php

namespace Alcedo\Rml\McpServer\Model\Content;

enum ContentTypes:string
{
    case TEXT = 'text';

    case AUDIO = 'audio';

    case IMAGE = 'image';

    case EMBEDDED_RESOURCE = 'embedded_resource';

    case RESOURCE_LINK = 'resource_link';

    public function getClass(): string
    {
        return match ($this) {
            self::TEXT => TextContent::class,
            self::AUDIO => AudioContent::class,
            self::IMAGE => ImageContent::class,
            self::EMBEDDED_RESOURCE => EmbeddedResource::class,
            self::RESOURCE_LINK => ResourceLink::class,
        };
    }
}


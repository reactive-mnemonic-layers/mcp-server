<?php

namespace Alcedo\Rml\McpServer\Model\Content;

enum ContentTypes:string
{
    case TEXT = 'text';

    case AUDIO = 'audio';

    case IMAGE = 'image';

    case EMBEDDED_RESOURCE = 'embedded_resource';

    case RESOURCE_LINK = 'resource_link';
}


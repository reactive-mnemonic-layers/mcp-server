<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use Alcedo\Rml\McpServer\Model\Icon;
use InvalidArgumentException;

class IconsValidator implements Validator
{
    public function validate(mixed $value): void
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('Icons property must be array');
        }
        foreach ($value as $icon) {
            if (!$icon instanceof Icon) {
                throw new InvalidArgumentException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }
}

<?php

namespace Alcedo\Rml\McpServer\Validator;

use Alcedo\Rml\McpServer\Contract\Validator;
use Alcedo\Rml\McpServer\Model\Icon;
use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * Validates that a value is an array of {@see Icon} instances.
 */
class IconsValidator implements Validator
{
    /**
     * @param mixed $value The value to validate.
     *
     * @return void
     *
     * @throws ValidationException If the value is not an array of Icon instances.
     */
    public function validate(mixed $value): void
    {
        if (!is_array($value)) {
            throw new ValidationException('Icons property must be array');
        }
        foreach ($value as $icon) {
            if (!$icon instanceof Icon) {
                throw new ValidationException('Every icon must be an instance of ' . Icon::class);
            }
        }
    }
}

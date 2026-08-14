<?php

namespace Alcedo\Rml\McpServer\Model;

use Alcedo\Rml\McpServer\Role;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use JsonSerializable;

/**
 * Optional hints describing how a piece of content or a resource should be
 * used, as defined by the MCP specification.
 *
 * The constructor validates that the priority is within the 0.0-1.0 range,
 * that every audience entry is a Role, and that lastModified, when given,
 * is a parseable date-time string.
 */
readonly class Annotations implements JsonSerializable
{
    /**
     * Constructor method.
     *
     * @param Role[] $audience The intended recipient(s) of the annotated content.
     * @param float|null $priority The importance of the annotated content, from 0.0 (least) to 1.0 (most).
     * @param string|null $lastModified The ISO 8601 date-time the annotated content was last modified.
     *
     * @throws InvalidArgumentException If audience contains a non-Role entry, priority is out of range,
     *                                  or lastModified is not a parseable date-time string.
     */
    public function __construct(
        private array $audience = [],
        private ?float $priority = null,
        private ?string $lastModified = null
    ) {
        $this->validateAudience($this->audience);
        $this->validatePriority($this->priority);
        $this->validateLastModified($this->lastModified);
    }

    /**
     * Validates that every audience entry is a Role instance.
     *
     * @param Role[] $audience The audience to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If an entry is not a Role instance.
     */
    private function validateAudience(array $audience): void
    {
        foreach ($audience as $role) {
            if (!$role instanceof Role) {
                throw new InvalidArgumentException('Every audience entry must be an instance of ' . Role::class);
            }
        }
    }

    /**
     * Validates that the priority, when given, is within the 0.0-1.0 range.
     *
     * @param float|null $priority The priority to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the priority is out of range.
     */
    private function validatePriority(?float $priority): void
    {
        if ($priority !== null && ($priority < 0.0 || $priority > 1.0)) {
            throw new InvalidArgumentException('Priority must be between 0.0 and 1.0');
        }
    }

    /**
     * Validates that lastModified, when given, is a parseable date-time string.
     *
     * @param string|null $lastModified The date-time string to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the date-time string cannot be parsed.
     */
    private function validateLastModified(?string $lastModified): void
    {
        if ($lastModified === null) {
            return;
        }

        try {
            new DateTimeImmutable($lastModified);
        } catch (Exception) {
            throw new InvalidArgumentException('Invalid lastModified date-time string');
        }
    }

    /**
     * Serializes the annotations into their MCP wire representation, omitting unset fields.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        $return = [];
        if ($this->audience !== []) {
            $return['audience'] = array_map(static fn (Role $role): string => $role->value, $this->audience);
        }
        if ($this->priority !== null) {
            $return['priority'] = $this->priority;
        }
        if ($this->lastModified !== null) {
            $return['lastModified'] = $this->lastModified;
        }

        return $return;
    }
}

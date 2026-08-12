<?php

namespace Alcedo\Rml\McpServer;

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
     * @param Role[] $audience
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

    private function validateAudience(array $audience): void
    {
        foreach ($audience as $role) {
            if (!$role instanceof Role) {
                throw new InvalidArgumentException('Every audience entry must be an instance of ' . Role::class);
            }
        }
    }

    private function validatePriority(?float $priority): void
    {
        if ($priority !== null && ($priority < 0.0 || $priority > 1.0)) {
            throw new InvalidArgumentException('Priority must be between 0.0 and 1.0');
        }
    }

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

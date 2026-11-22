<?php

namespace Alcedo\Rml\McpServer\RateLimit;

/**
 * Everything this package actually has on hand about a "tools/call"
 * invocation when deciding whether to rate-limit it.
 *
 * Deliberately carries no caller identity: {@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure}
 * has no notion of who is calling (no session, no authenticated principal) —
 * that is resolved entirely downstream. A {@see \Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver}
 * that needs to key by caller must source that identity itself (e.g. from
 * its own request-scoped service), not from this context.
 */
final readonly class RateLimitContext
{
    /**
     * Constructor method; use {@see self::forCall()} instead.
     *
     * @param string $toolName The name of the tool being called.
     * @param array $arguments The arguments the tool is being called with.
     * @param array $meta The request's `_meta` bag.
     * @param string $argumentsHash A hash of $arguments, for a key resolver or store that
     *                              wants to distinguish counters per distinct argument set
     *                              without carrying the arguments themselves as a key.
     */
    public function __construct(
        public string $toolName,
        public array $arguments,
        public array $meta,
        public string $argumentsHash
    ) {
        // ...
    }

    /**
     * Builds the context for a single "tools/call" invocation.
     *
     * @param string $toolName The name of the tool being called.
     * @param array $arguments The arguments the tool is being called with.
     * @param array $meta The request's `_meta` bag.
     *
     * @return self
     */
    public static function forCall(string $toolName, array $arguments, array $meta): self
    {
        return new self($toolName, $arguments, $meta, hash('sha256', self::encodeArguments($arguments)));
    }

    /**
     * Encodes $arguments for hashing, tolerating invalid UTF-8 (substituting the
     * invalid bytes rather than failing outright) and falling back to
     * {@see serialize()} on any other encoding failure, so that two different,
     * not-cleanly-JSON-encodable argument sets never collapse into the same hash
     * the way a bare `json_encode($arguments) ?: ''` would.
     *
     * @param array $arguments The arguments to encode.
     *
     * @return string
     */
    private static function encodeArguments(array $arguments): string
    {
        $encoded = json_encode($arguments, JSON_INVALID_UTF8_SUBSTITUTE);

        return $encoded !== false ? $encoded : serialize($arguments);
    }
}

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
     * @var string Lazily computed and memoized by {@see self::argumentsHash()};
     *             left uninitialized until then so a call whose resolved
     *             configuration never consults it (e.g. the shipped {@see
     *             ToolOnlyRateLimitKeyResolver}, or a call that resolves to no
     *             configuration at all) never pays for hashing the arguments.
     */
    private string $argumentsHash;

    /**
     * Constructor method; use {@see self::forCall()} or {@see self::forUnknownTool()}
     * instead.
     *
     * @param string $toolName The tool name the call named. When {@see self::$toolExists}
     *                          is false, this is unverified, client-supplied input — not a
     *                          real tool's identity — and must not be used to key or
     *                          scope the call (see {@see self::$toolExists}).
     * @param array $arguments The arguments the tool is being called with.
     * @param array $meta The request's `_meta` bag.
     * @param bool $toolExists Whether $toolName resolved to a real, registered tool.
     */
    public function __construct(
        public string $toolName,
        public array $arguments,
        public array $meta,
        public bool $toolExists = true
    ) {
        // ...
    }

    /**
     * Builds the context for a single "tools/call" invocation of a tool that was
     * successfully resolved.
     *
     * @param string $toolName The name of the tool being called.
     * @param array $arguments The arguments the tool is being called with.
     * @param array $meta The request's `_meta` bag.
     *
     * @return self
     */
    public static function forCall(string $toolName, array $arguments, array $meta): self
    {
        return new self($toolName, $arguments, $meta);
    }

    /**
     * Builds the context for a "tools/call" naming a tool that does not exist —
     * {@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure} still consults a
     * configured rate limit for it (so probing with bogus tool names cannot bypass
     * one entirely), but $toolName here is unverified, attacker-controlled input,
     * not a real tool's identity. A {@see \Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver}
     * MUST NOT key or scope by $toolName when {@see self::$toolExists} is false —
     * doing so would let an attacker manufacture an unlimited number of fresh,
     * individually-unthrottled counters simply by varying the name on every probe.
     *
     * @param string $toolName The (unverified) tool name the call named.
     * @param array $arguments The arguments the call carried.
     * @param array $meta The request's `_meta` bag.
     *
     * @return self
     */
    public static function forUnknownTool(string $toolName, array $arguments, array $meta): self
    {
        return new self($toolName, $arguments, $meta, false);
    }

    /**
     * A hash of {@see self::$arguments}, for a key resolver or store that wants to
     * distinguish counters per distinct argument set without carrying the
     * arguments themselves as a key. Guaranteed never to throw, regardless of what
     * {@see self::$arguments} contains — see {@see self::encodeArguments()}.
     *
     * @return string
     */
    public function argumentsHash(): string
    {
        if (!isset($this->argumentsHash)) {
            $this->argumentsHash = hash('sha256', self::encodeArguments($this->arguments));
        }

        return $this->argumentsHash;
    }

    /**
     * Encodes $arguments for hashing, falling through three layers, each only
     * reached when the previous one fails: {@see json_encode()} (tolerating
     * invalid UTF-8 by substituting it rather than failing outright, the only
     * realistic case for arguments that actually came from a decoded JSON-RPC
     * request); {@see serialize()} (handles everything json_encode() cannot, e.g.
     * NAN/INF, but can itself throw for a handful of exotic values such as a
     * Closure); and finally {@see self::fingerprint()}, which cannot throw for any
     * PHP value, as the backstop. Without this last layer, a public factory like
     * {@see self::forCall()} accepting arbitrary arguments would document
     * `argumentsHash()` as "safe" while still being able to throw for a value a
     * caller other than this package's own JSON-RPC path might pass.
     *
     * @param array $arguments The arguments to encode.
     *
     * @return string
     */
    private static function encodeArguments(array $arguments): string
    {
        $encoded = json_encode($arguments, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded !== false) {
            return $encoded;
        }

        try {
            return serialize($arguments);
        } catch (\Throwable) {
            return self::fingerprint($arguments);
        }
    }

    /**
     * A best-effort, collision-tolerant (but never-throwing) textual fingerprint of
     * an arbitrary value, used only once {@see json_encode()} and {@see serialize()}
     * have both already failed.
     *
     * @param mixed $value The value to fingerprint.
     *
     * @return string
     */
    private static function fingerprint(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = $key . ':' . self::fingerprint($item);
            }

            return implode(',', $parts);
        }

        if (is_scalar($value) || $value === null) {
            return var_export($value, true);
        }

        return get_debug_type($value);
    }
}

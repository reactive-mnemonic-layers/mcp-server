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
 *
 * When {@see self::$toolExists} is false, every one of {@see self::$toolName},
 * {@see self::$arguments}, {@see self::$meta}, and {@see self::argumentsHash()}
 * is unverified, attacker-controlled input for a tool that does not exist —
 * not just the name. `$meta` is the request's raw `_meta` bag, exactly as
 * client-supplied as the name and arguments it travels alongside, so it is
 * no safer to key by. A {@see \Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver}
 * MUST NOT key or scope by any of them in that case; varying any one of them
 * on every probe would manufacture a fresh, individually-unthrottled counter
 * exactly as varying the name alone would. {@see self::argumentsHash()}
 * already enforces this for itself (collapsing to a fixed value whenever
 * `$toolExists` is false); the raw {@see self::$arguments} and {@see
 * self::$meta} arrays carry no equivalent protection, since both are public
 * properties a resolver could still read directly instead of going through
 * {@see self::argumentsHash()}.
 */
final readonly class RateLimitContext
{
    /**
     * The fixed sentinel {@see self::argumentsHash()} collapses to when {@see
     * self::$toolExists} is false, and the one {@see ToolOnlyRateLimitKeyResolver::resolve()}
     * returns as the key itself for the same case -- a shared constant between the
     * two rather than the identical literal independently copy-pasted into each, so
     * a future change to it (e.g. namespacing it, or avoiding collision with a real
     * tool literally named this) cannot update one copy and silently miss the other,
     * reopening the exact probing bypass both describe as unacceptable.
     */
    public const string UNKNOWN_TOOL_SENTINEL = 'unknown-tool';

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
     * instead — private so that every context is built through one of those two,
     * never with an unverified tool name defaulting silently to `$toolExists = true`.
     *
     * @param string $toolName The tool name the call named. When {@see self::$toolExists}
     *                          is false, this is unverified, client-supplied input — not a
     *                          real tool's identity — and must not be used to key or
     *                          scope the call (see {@see self::$toolExists}).
     * @param array $arguments The arguments the tool is being called with.
     * @param array $meta The request's `_meta` bag.
     * @param bool $toolExists Whether $toolName resolved to a real, registered tool.
     */
    private function __construct(
        public string $toolName,
        public array $arguments,
        public array $meta,
        public bool $toolExists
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
        return new self($toolName, $arguments, $meta, true);
    }

    /**
     * Builds the context for a "tools/call" naming a tool that does not exist —
     * {@see \Alcedo\Rml\McpServer\Procedures\ToolsProcedure} still consults a
     * configured rate limit for it (so probing with bogus tool names cannot bypass
     * one entirely), but $toolName, $arguments, AND $meta here are all unverified,
     * attacker-controlled input, not a real tool's identity. A {@see
     * \Alcedo\Rml\McpServer\Contract\RateLimitKeyResolver} MUST NOT key or scope by
     * any of them when {@see self::$toolExists} is false — doing so would let an
     * attacker manufacture an unlimited number of fresh, individually-unthrottled
     * counters simply by varying that one field on every probe.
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
     * The hash is EXACT, not canonical: the same logical arguments with keys in a
     * different order, or `1` sent as `1.0`, hash differently. Use it to tell
     * distinct calls apart (e.g. caching or deduplication), never as the only
     * component of a key meant to LIMIT a client -- a client can always vary its
     * arguments (any value, not only key order) to land in a fresh counter. Pair
     * it with a caller-identity or tool-level key that the client cannot vary.
     *
     * Returns a fixed value, ignoring the actual arguments entirely, when {@see
     * self::$toolExists} is false: those arguments are unverified, attacker-controlled
     * input for a tool that does not exist, and hashing them for real would let an
     * attacker manufacture a fresh, individually-unthrottled counter on every probe
     * simply by varying the arguments instead of the tool name — the same bypass
     * {@see self::forUnknownTool()}'s own docblock describes for `toolName`.
     *
     * @return string
     */
    public function argumentsHash(): string
    {
        if (!isset($this->argumentsHash)) {
            $this->argumentsHash = $this->toolExists
                ? hash('sha256', self::encodeArguments($this->arguments))
                : self::UNKNOWN_TOOL_SENTINEL;
        }

        return $this->argumentsHash;
    }

    /**
     * Encodes $arguments for hashing. This is purely an internal, non-interoperable
     * key-building convenience — never exposed on the wire, never unserialized back
     * — so {@see serialize()} is used directly rather than {@see json_encode()}:
     * unlike json_encode(), it has no restriction on invalid UTF-8 and handles
     * NAN/INF without issue, so it alone already covers everything a
     * json_encode()-first tier would have, with one fewer layer to reason about.
     * It can still itself throw for a handful of exotic values (e.g. a Closure),
     * so {@see self::fingerprint()} — which cannot throw for any PHP value — is
     * kept as the backstop. Without that backstop, a public factory like {@see
     * self::forCall()} accepting arbitrary arguments would document
     * `argumentsHash()` as "safe" while still being able to throw for a value a
     * caller other than this package's own JSON-RPC path might pass.
     *
     * @param array $arguments The arguments to encode.
     *
     * @return string
     */
    private static function encodeArguments(array $arguments): string
    {
        try {
            return serialize($arguments);
        } catch (\Throwable) {
            return self::fingerprint($arguments);
        }
    }

    /**
     * The deepest {@see self::fingerprint()} will recurse into a nested array before
     * giving up and reporting the rest as a fixed placeholder — a bound, not a
     * realistic limit: it only ever matters for a circular array (one containing a
     * reference to itself), which would otherwise recurse forever. {@see serialize()}
     * handles a circular array on its own without failing, so {@see self::fingerprint()}
     * is reached for one only when *something else* in the same argument set also
     * makes serialize() fail (e.g. a Closure next to the cycle) — but once reached,
     * it must still guarantee termination on its own, since nothing upstream of it
     * does.
     */
    private const int FINGERPRINT_MAX_DEPTH = 32;

    /**
     * The most values — arrays AND scalar leaves alike, every single recursive
     * call — {@see self::fingerprint()} will visit in total before giving up,
     * regardless of depth. A depth bound alone is not enough for two different
     * reasons: a branching (not just linear) structure — e.g. `$a = []; for
     * (...) { $a = [$a, $a]; }`, built cheaply via PHP's own copy-on-write, but
     * logically a tree with up to 2^31 leaves after 31 levels — would otherwise
     * still require visiting every node to build the result string, even while
     * {@see self::FINGERPRINT_MAX_DEPTH} is never exceeded; and a wide, flat
     * array of millions of scalar leaves never recurses deeply at all, so a
     * bound that only counted array nodes (an earlier version of this bound
     * did exactly that) would not catch it either. {@see self::$arguments}
     * coming from an actual decoded JSON-RPC request can never reach either
     * shape (JSON has no way to express shared/cyclic structure the way PHP's
     * own array assignment can, and a request large enough to carry millions
     * of scalar leaves is self-limiting on size alone), but {@see
     * self::forCall()} is a public factory any caller can pass arbitrary
     * arguments to.
     */
    private const int FINGERPRINT_MAX_NODES = 10_000;

    /**
     * A best-effort, collision-tolerant (but never-throwing, and always-terminating
     * in bounded total work — see {@see self::FINGERPRINT_MAX_DEPTH} and {@see
     * self::FINGERPRINT_MAX_NODES}) textual fingerprint of an arbitrary value,
     * used only once {@see serialize()} has already failed.
     *
     * @param array $arguments The arguments to fingerprint.
     *
     * @return string
     */
    private static function fingerprint(array $arguments): string
    {
        $visited = 0;

        return self::fingerprintRecursive($arguments, 0, $visited);
    }

    /**
     * @param mixed $value The value to fingerprint.
     * @param int $depth The current recursion depth.
     * @param int $visited The total values visited so far (every call, not just
     *                       array ones -- a wide, flat array of a million scalar
     *                       leaves must count against the budget exactly as a deep
     *                       or branching one does), updated in place.
     *
     * @return string
     */
    private static function fingerprintRecursive(mixed $value, int $depth, int &$visited): string
    {
        if (++$visited > self::FINGERPRINT_MAX_NODES) {
            return 'fingerprint-limit-exceeded';
        }

        if (is_array($value)) {
            if ($depth >= self::FINGERPRINT_MAX_DEPTH) {
                return 'fingerprint-limit-exceeded';
            }

            $parts = [];
            foreach ($value as $key => $item) {
                // Breaks the loop itself, not just the recursive call about to be
                // made: each individual fingerprintRecursive() call already turns
                // into an O(1) budget-exceeded return once $visited passes the
                // limit, but a wide, flat, non-nested array (never recursing deep
                // enough to trip FINGERPRINT_MAX_DEPTH, and never visiting a value
                // that pushes $visited over the limit from WITHIN a recursive call)
                // would otherwise keep this enclosing loop iterating once per
                // remaining top-level key regardless -- total work scaling with the
                // array's width, not the fixed budget this bound exists to enforce.
                if ($visited > self::FINGERPRINT_MAX_NODES) {
                    break;
                }

                $parts[] = $key . ':' . self::fingerprintRecursive($item, $depth + 1, $visited);
            }

            return implode(',', $parts);
        }

        if (is_scalar($value) || $value === null) {
            return var_export($value, true);
        }

        return get_debug_type($value);
    }
}

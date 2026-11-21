<?php

namespace Alcedo\Rml\McpServer\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\OriginNotAllowedException;
use Psr\Http\Message\RequestInterface;

/**
 * Validates the `Origin` header on every incoming request, as the MCP
 * specification requires, to prevent DNS rebinding attacks against the
 * Streamable HTTP transport.
 *
 * An absent `Origin` header is not a violation: non-browser clients (the
 * common case for an MCP client) do not send one, and per RFC 6454 its
 * absence does not imply a cross-origin request. When present, the origin
 * is checked against the given allow-list; when no allow-list is
 * configured, it is instead compared against the request's own `Host`
 * header (a same-origin check), which is a safe, zero-configuration
 * default against rebinding from an unrelated origin.
 */
final class OriginHeaderValidator implements RequestValidatorInterface
{
    private const HEADER = 'Origin';

    /**
     * @param string[] $allowedOrigins Origins allowed in addition to the request's own
     *                                 host, e.g. "https://example.com". Empty means
     *                                 same-origin only.
     */
    public function __construct(private readonly array $allowedOrigins = [])
    {
        // ...
    }

    /**
     * @param RequestInterface $request The request whose Origin header is checked.
     *
     * @return void
     *
     * @throws OriginNotAllowedException If the Origin header is present and not allowed.
     */
    public function validate(RequestInterface $request): void
    {
        $origin = $request->getHeaderLine(self::HEADER);
        if ($origin === '') {
            return;
        }

        if (in_array($origin, $this->allowedOrigins, true)) {
            return;
        }

        if ($this->allowedOrigins === [] && $this->isSameOrigin($origin, $request)) {
            return;
        }

        throw OriginNotAllowedException::forOrigin($origin);
    }

    /**
     * @param string $origin The Origin header value.
     * @param RequestInterface $request The request carrying the Host header to compare against.
     *
     * @return bool Whether the origin's host matches the request's own Host header.
     */
    private function isSameOrigin(string $origin, RequestInterface $request): bool
    {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $host = $request->getHeaderLine('Host');
        [$requestHost, $requestPort] = array_pad(explode(':', $host, 2), 2, null);

        if ($originHost === null || $originHost === false || strcasecmp($originHost, (string) $requestHost) !== 0) {
            return false;
        }

        return (string) ($originPort ?? '') === (string) ($requestPort ?? '');
    }
}

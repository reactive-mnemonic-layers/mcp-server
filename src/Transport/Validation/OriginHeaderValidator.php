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
 * is checked against the given allow-list. When no allow-list is
 * configured, only pages on the machine itself are allowed: the origin must
 * be a loopback address and match the request's own `Host` header.
 *
 * That the origin matches `Host` is not enough for any other name. In a DNS
 * rebinding attack, the attacker's own domain is made to point to the server,
 * so both headers have that domain.
 *
 * The check relies on the browser to send `Origin`, as current browsers do
 * with every POST request.
 */
final class OriginHeaderValidator implements RequestValidatorInterface
{
    private const HEADER = 'Origin';

    /**
     * The hosts that always mean the machine itself, whatever a DNS server says.
     */
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param string[] $allowedOrigins The only origins to allow, exactly as a browser sends
     *                                 them, e.g. "https://example.com". Empty means only
     *                                 loopback origins that match the request's own host.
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

        if ($this->allowedOrigins === [] && $this->isSameLoopbackOrigin($origin, $request)) {
            return;
        }

        throw OriginNotAllowedException::forOrigin($origin);
    }

    /**
     * @param string $origin The Origin header value.
     * @param RequestInterface $request The request carrying the Host header to compare against.
     *
     * @return bool Whether the origin's host is a loopback address, and it (and the effective
     *              port) matches the request's own Host header.
     */
    private function isSameLoopbackOrigin(string $origin, RequestInterface $request): bool
    {
        $originHost = parse_url($origin, PHP_URL_HOST);
        if (!is_string($originHost) || !in_array(strtolower($originHost), self::LOOPBACK_HOSTS, true)) {
            return false;
        }

        $scheme = strtolower((string) (parse_url($origin, PHP_URL_SCHEME) ?? ''));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $originPort = parse_url($origin, PHP_URL_PORT) ?? $defaultPort;

        // Reparse the Host header the same way as a URL's authority, by giving it a
        // scheme-relative prefix: this handles a bracketed IPv6 literal (e.g. "[::1]:8080")
        // the same way parse_url() already does for $origin, instead of a naive explode()
        // on ":" that would split the literal's own colons.
        $host = $request->getHeaderLine('Host');
        $requestHost = parse_url('//' . $host, PHP_URL_HOST);
        $requestPort = parse_url('//' . $host, PHP_URL_PORT) ?? $defaultPort;

        if (!is_string($requestHost) || strcasecmp($originHost, $requestHost) !== 0) {
            return false;
        }

        return $originPort === $requestPort;
    }
}

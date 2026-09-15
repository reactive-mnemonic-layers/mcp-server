<?php

namespace Alcedo\Rml\McpServer\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\UnsupportedHttpMethodException;
use Psr\Http\Message\RequestInterface;

/**
 * Ensures the request was made using one of the HTTP methods the MCP
 * endpoint accepts.
 */
final class HttpMethodValidator implements RequestValidatorInterface
{
    /**
     * @param string[] $allowedMethods
     */
    public function __construct(private readonly array $allowedMethods = ['POST'])
    {
        // ...
    }

    /**
     * @param RequestInterface $request The request whose HTTP method is checked.
     *
     * @return void
     *
     * @throws UnsupportedHttpMethodException If the request method is not allowed.
     */
    public function validate(RequestInterface $request): void
    {
        $method = strtoupper($request->getMethod());
        if (!in_array($method, $this->allowedMethods, true)) {
            throw UnsupportedHttpMethodException::forMethod($method, $this->allowedMethods);
        }
    }
}

<?php

namespace Alcedo\Rml\McpServer\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\NotAcceptableException;
use Psr\Http\Message\RequestInterface;

/**
 * Ensures the client declared it can accept a media type the transport is
 * able to produce. Per RFC 7231, an absent Accept header means the client
 * accepts anything, so it is not treated as a violation.
 */
final class AcceptHeaderValidator implements RequestValidatorInterface
{
    private const HEADER = 'Accept';

    /**
     * @param string[] $supportedMediaTypes
     */
    public function __construct(private readonly array $supportedMediaTypes = ['application/json'])
    {
        // ...
    }

    /**
     * @param RequestInterface $request The request whose Accept header is checked.
     *
     * @return void
     *
     * @throws NotAcceptableException If none of the requested media types can be produced.
     */
    public function validate(RequestInterface $request): void
    {
        $accept = $request->getHeaderLine(self::HEADER);
        if ($accept === '' || str_contains($accept, '*/*')) {
            return;
        }

        foreach ($this->supportedMediaTypes as $mediaType) {
            if (str_contains($accept, $mediaType)) {
                return;
            }
        }

        throw NotAcceptableException::forAcceptHeader($accept, $this->supportedMediaTypes);
    }
}

<?php

namespace Alcedo\Rml\McpServer\Transport\Validation;

use Alcedo\Rml\McpServer\Exception\MissingHeaderException;
use Alcedo\Rml\McpServer\Exception\UnsupportedContentTypeException;
use Psr\Http\Message\RequestInterface;

/**
 * Ensures the request body is declared as one of the media types the
 * transport knows how to decode.
 */
final class ContentTypeValidator implements RequestValidatorInterface
{
    private const HEADER = 'Content-Type';

    /**
     * @param string[] $supportedContentTypes
     */
    public function __construct(private readonly array $supportedContentTypes = ['application/json'])
    {
        // ...
    }

    /**
     * @param RequestInterface $request The request whose Content-Type header is checked.
     *
     * @return void
     *
     * @throws MissingHeaderException If the Content-Type header is absent.
     * @throws UnsupportedContentTypeException If the declared media type cannot be decoded.
     */
    public function validate(RequestInterface $request): void
    {
        if (!$request->hasHeader(self::HEADER)) {
            throw MissingHeaderException::forHeader(self::HEADER);
        }

        $contentType = $request->getHeaderLine(self::HEADER);
        $mediaType = strtolower(trim(strtok($contentType, ';')));

        if (!in_array($mediaType, $this->supportedContentTypes, true)) {
            throw UnsupportedContentTypeException::forContentType($contentType, $this->supportedContentTypes);
        }
    }
}

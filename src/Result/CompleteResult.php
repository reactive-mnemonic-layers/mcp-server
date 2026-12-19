<?php

namespace Alcedo\Rml\McpServer\Result;

use Alcedo\Rml\McpServer\Exception\ValidationException;

/**
 * The result returned by the server for a "completion/complete" request,
 * as defined by the MCP specification: the matching completion values for
 * the requested argument, with optional pagination hints.
 *
 * The constructor validates that no more than 100 values are given, as
 * the specification requires.
 */
readonly class CompleteResult extends Result
{
    private const int MAX_VALUES = 100;

    /**
     * Constructor method.
     *
     * @param string $resultType The result's type discriminator.
     * @param string[] $values The matching completion values; at most 100.
     * @param int|null $total The total number of matching values, which may exceed
     *                        the number actually returned.
     * @param bool|null $hasMore Whether more completion values exist beyond the ones
     *                           returned here, even when the exact total is unknown.
     * @param array $meta The result's `_meta` bag, included in the serialized output when non-empty.
     *
     * @throws ValidationException If more than 100 values are given.
     */
    public function __construct(
        string $resultType,
        private array $values,
        private ?int $total = null,
        private ?bool $hasMore = null,
        array $meta = []
    ) {
        if (count($this->values) > self::MAX_VALUES) {
            throw new ValidationException(sprintf('A completion result must not carry more than %d values', self::MAX_VALUES));
        }

        parent::__construct($resultType, $meta);
    }

    /**
     * @return array The completion values, nested under their own "completion" key,
     *               along with the optional pagination hints.
     */
    public function properties(): array
    {
        $completion = ['values' => $this->values];
        if ($this->total !== null) {
            $completion['total'] = $this->total;
        }
        if ($this->hasMore !== null) {
            $completion['hasMore'] = $this->hasMore;
        }

        return ['completion' => $completion];
    }
}

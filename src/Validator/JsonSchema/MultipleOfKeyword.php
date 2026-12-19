<?php

namespace Alcedo\Rml\McpServer\Validator\JsonSchema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\ErrorTrait;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/**
 * Checks "multipleOf" on the decimal digits of the numbers. The library divides floats, for
 * which 100.1 is no multiple of 0.01.
 *
 * @internal
 */
final class MultipleOfKeyword extends KeywordParser implements Keyword
{
    use ErrorTrait;

    /**
     * @var int|float The number that the value has to be a multiple of.
     */
    private int|float $divisor = 1;

    /**
     * @inheritDoc
     */
    public function type(): string
    {
        return self::TYPE_NUMBER;
    }

    /**
     * @inheritDoc
     */
    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
    {
        if (!$this->keywordExists($info->data())) {
            return null;
        }

        $divisor = $this->keywordValue($info->data());
        if ((!is_int($divisor) && !is_float($divisor)) || $divisor <= 0) {
            throw $this->keywordException('{keyword} must be a number greater than 0', $info);
        }

        $keyword = new self($this->keyword);
        $keyword->divisor = $divisor;

        return $keyword;
    }

    /**
     * @inheritDoc
     */
    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        return $this->isMultiple($context->currentData())
            ? null
            : $this->error($schema, $context, 'multipleOf', 'Not a multiple', ['divisor' => $this->divisor]);
    }

    /**
     * @param int|float $number The value.
     *
     * @return bool
     */
    private function isMultiple(int|float $number): bool
    {
        if (is_float($number) && floor($number) === $number && abs($number) < PHP_INT_MAX) {
            $number = (int) $number;
        }
        [$digits, $exponent] = $this->decimal($number);
        [$divisorDigits, $divisorExponent] = $this->decimal($this->divisor);

        // Both as integers, in units of the smaller exponent.
        $shift = min($exponent, $divisorExponent);
        $digits .= str_repeat('0', $exponent - $shift);
        $divisorDigits .= str_repeat('0', $divisorExponent - $shift);
        if (strlen($divisorDigits) > 17) {
            // More than an integer holds, as for a tiny value and a huge divisor.
            return fmod($number, $this->divisor) === 0.0;
        }

        // Long division, which only needs the remainder so far.
        $divisor = (int) $divisorDigits;
        $remainder = 0;
        foreach (str_split($digits) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % $divisor;
        }

        return $remainder === 0;
    }

    /**
     * @param int|float $number The number.
     *
     * @return array{string, int} Its digits without the sign, and the power of ten to multiply
     *                            them by.
     */
    private function decimal(int|float $number): array
    {
        // 15 digits are what a float can hold for sure: 0.1 + 0.2 is 0.30000000000000004.
        $notation = is_int($number) ? (string) $number : sprintf('%.14e', $number);
        preg_match('/^-?(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?$/i', $notation, $parts);
        $fraction = rtrim($parts[2] ?? '', '0');

        return [$parts[1] . $fraction, (int) ($parts[3] ?? 0) - strlen($fraction)];
    }
}

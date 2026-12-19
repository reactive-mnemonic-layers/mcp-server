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
     * @param string $keyword "multipleOf".
     * @param ValidationLimits $limits The limits of the current validation.
     */
    public function __construct(string $keyword, private readonly ValidationLimits $limits)
    {
        parent::__construct($keyword);
    }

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

        $keyword = new self($this->keyword, $this->limits);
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
        $divisor = $this->shortest($this->divisor);
        if ($this->divides($divisor, $this->shortest($number))) {
            return true;
        }
        if (is_int($number)) {
            return false;
        }
        if (floor($number) === $number) {
            // Beyond 64 bits the shortest notation ends in zeros that the number does not have.
            return $this->divides($divisor, number_format($number, 0, '', ''));
        }

        // Computed numbers are off in the last digit, such as 0.1 + 0.2. That is forgiven as
        // long as it is nothing compared to the divisor.
        $rounded = $this->notation($number, 15);

        return abs((float) $rounded - $number) <= $this->divisor * 1e-9 && $this->divides($divisor, $rounded);
    }

    /**
     * @param int|float $number The number.
     *
     * @return string The shortest notation that stands for it, as it was in the JSON. Encoding it
     *                again gives another one with some values of "serialize_precision".
     */
    private function shortest(int|float $number): string
    {
        if (is_int($number)) {
            return (string) $number;
        }

        for ($digits = 15; $digits < 17; $digits++) {
            $notation = $this->notation($number, $digits);
            if ((float) $notation === $number) {
                return $notation;
            }
        }

        return $this->notation($number, 17);
    }

    /**
     * @param float $number The number.
     * @param int $digits How many significant digits to write.
     *
     * @return string
     */
    private function notation(float $number, int $digits): string
    {
        // Some locales have a decimal comma.
        return str_replace(',', '.', sprintf('%.' . ($digits - 1) . 'e', $number));
    }

    /**
     * @param string $divisor The notation of a positive number.
     * @param string $number The notation of a number.
     *
     * @return bool Whether the number is a multiple of the divisor.
     */
    private function divides(string $divisor, string $number): bool
    {
        [$digits, $exponent] = $this->decimal($number);
        [$divisorDigits, $divisorExponent] = $this->decimal($divisor);

        // Both as integers, in units of the smaller exponent.
        $shift = min($exponent, $divisorExponent);
        $digits .= str_repeat('0', $exponent - $shift);
        $divisorDigits = ltrim($divisorDigits . str_repeat('0', $divisorExponent - $shift), '0');
        if (strlen($divisorDigits) > 17) {
            // More than an integer holds, as for a tiny value and a huge divisor.
            return fmod((float) $number, (float) $divisor) === 0.0;
        }

        // Long division, which only needs the remainder so far. 1e300 has 300 digits.
        $this->limits->spend(strlen($digits) >> 4);
        $divisor = (int) $divisorDigits;
        $remainder = 0;
        foreach (str_split($digits) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % $divisor;
        }

        return $remainder === 0;
    }

    /**
     * @param string $notation The notation of a number.
     *
     * @return array{string, int} Its digits without the sign, and the power of ten to multiply
     *                            them by.
     */
    private function decimal(string $notation): array
    {
        preg_match('/^-?(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?$/i', $notation, $parts);
        $fraction = rtrim($parts[2] ?? '', '0');

        return [$parts[1] . $fraction, (int) ($parts[3] ?? 0) - strlen($fraction)];
    }
}

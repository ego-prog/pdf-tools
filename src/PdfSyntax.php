<?php

declare(strict_types=1);

/**
 * Números e matrizes como se escrevem dentro de um PDF.
 */
final class PdfSyntax
{
    public static function number(float|int $value, int $decimals = 3): string
    {
        $formatted = rtrim(rtrim(sprintf('%.' . $decimals . 'F', $value), '0'), '.');

        return $formatted === '-0' ? '0' : $formatted;
    }

    /** @param list<float|int> $matrix */
    public static function matrix(array $matrix, int $decimals = 3): string
    {
        return implode(' ', array_map(
            static fn (float|int $value): string => self::number($value, $decimals),
            $matrix
        ));
    }
}

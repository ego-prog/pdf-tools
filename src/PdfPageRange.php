<?php

declare(strict_types=1);

/**
 * Páginas escritas pelo usuário, como "1,3-5".
 */
final class PdfPageRange
{
    /**
     * Valida contra o número de páginas e devolve no formato do qpdf. Vazio = todas ("1-z").
     */
    public static function parse(string $pages, int $pageCount): string
    {
        $pages = preg_replace('/\s+/', '', $pages) ?? '';

        if ($pages === '') {
            return '1-z';
        }

        if (!preg_match('/^\d+(-\d+)?(,\d+(-\d+)?)*$/', $pages)) {
            throw new PdfToolException(
                'invalid_pages',
                'Informe as páginas como no exemplo: 1,3-5.'
            );
        }

        foreach (explode(',', $pages) as $part) {
            [$first, $last] = array_map('intval', explode('-', $part)) + [1 => null];
            $last ??= $first;

            if ($first < 1 || $last < $first || $last > $pageCount) {
                throw new PdfToolException(
                    'invalid_pages',
                    "Páginas fora do documento: {$part} (o PDF tem {$pageCount} " . ($pageCount === 1 ? 'página' : 'páginas') . ').',
                    400,
                    ['pages' => $pageCount]
                );
            }
        }

        return $pages;
    }
}

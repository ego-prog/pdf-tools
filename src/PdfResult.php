<?php

declare(strict_types=1);

/**
 * PDF gerado por uma operação e o que foi feito com ele.
 */
final class PdfResult
{
    /**
     * @param list<int> $signedIndices   arquivos de entrada (base 0) que
     *                                   tinham assinatura digital e
     *                                   receberam o aviso
     * @param ?int      $compressionDpi  resolução usada para caber no
     *                                   limite; null = sem compactação
     * @param ?list<int> $ocrPages       páginas reconhecidas (a partir de
     *                                   1); null = a operação não faz OCR
     */
    public function __construct(
        public readonly string $path,
        public readonly array $signedIndices = [],
        public readonly ?int $compressionDpi = null,
        public readonly ?array $ocrPages = null
    ) {}
}

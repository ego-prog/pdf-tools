<?php

declare(strict_types=1);

/**
 * Cópia só com as páginas pedidas.
 */
final class PdfSplit
{
    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /**
     * @param string $inputFile PDF sem senha de abertura
     * @param string $range     páginas no formato do qpdf, como "3,1-2"
     */
    public function extract(string $inputFile, string $outputFile, string $range): void
    {
        PdfFile::assertValidInput($inputFile);
        PdfFile::assertOutput($outputFile, [$inputFile]);

        // Partindo de --empty, só entra o que as páginas escolhidas usam: o
        // conteúdo das outras não pode ir junto, nem pelos recursos que o
        // gerador compartilhou entre todas.
        $this->process->runQpdf(
            ['--remove-unreferenced-resources=yes', '--empty', '--pages', $inputFile, $range, '--', $outputFile],
            dirname($outputFile),
            allowWarnings: true
        );

        PdfFile::assertCreated($outputFile, 'O PDF com as páginas pedidas não foi criado.');
    }
}

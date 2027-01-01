<?php

declare(strict_types=1);

/** Imagem (PNG) de uma página, como o leitor de PDF a mostra: para escolher onde vai o carimbo. */
final class PdfPageImage
{
    /** Pontos por polegada da imagem: 80 dá 661 px de largura numa A4. */
    public const DPI = 80;

    public function __construct(
        private readonly PdfProcess $process,
        private readonly string $pdftoppm = '/usr/bin/pdftoppm'
    ) {}

    /** @return int número de páginas do documento */
    public function render(string $inputFile, string $outputFile, int $page): int
    {
        $pages = (int) trim($this->process->runQpdf(['--show-npages', $inputFile], dirname($outputFile), allowWarnings: true));

        if ($page < 1 || $page > $pages) {
            throw new PdfToolException('invalid_request', 'Essa página não existe no PDF.');
        }

        $prefix = preg_replace('/\.png$/', '', $outputFile);
        $this->process->run([
            $this->pdftoppm, '-r', (string) self::DPI, '-cropbox', '-f', (string) $page, '-l', (string) $page,
            '-png', '-singlefile', $inputFile, $prefix,
        ]);
        PdfFile::assertCreated($outputFile, 'A imagem da página não foi criada.');

        return $pages;
    }
}

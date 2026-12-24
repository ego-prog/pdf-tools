<?php

declare(strict_types=1);

/**
 * Padroniza as páginas em A4, em pé ou deitada conforme cada uma.
 *
 * Página maior é reduzida para caber; menor fica no tamanho original,
 * centralizada na folha. O conteúdo não é redesenhado: cada página entra
 * como está (qpdf --underlay) sobre uma folha A4 em branco.
 */
final class PdfA4
{
    public const SHORT = 595.28;
    public const LONG = 841.89;

    // Folga para os arredondamentos de quem gerou o PDF.
    private const TOLERANCE = 2.0;

    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /** Quanto uma página deste tamanho é reduzida para caber na folha (1 = nada). */
    public static function scale(float $width, float $height): float
    {
        return min(1.0, self::SHORT / max(1.0, min($width, $height)), self::LONG / max(1.0, max($width, $height)));
    }

    /**
     * @return bool false = todas as páginas já eram A4; nada é gravado.
     */
    public function fit(string $inputFile, string $outputFile): bool
    {
        [, $pages] = PdfPages::read($this->process, $inputFile, $outputFile . '.json');

        $sheets  = [];
        $changed = false;

        foreach ($pages as $page) {
            [$width, $height] = PdfPages::visibleSize($page);

            $sheet    = $width > $height ? [self::LONG, self::SHORT] : [self::SHORT, self::LONG];
            $sheets[] = $sheet;
            $changed  = $changed
                || abs($width - $sheet[0]) > self::TOLERANCE
                || abs($height - $sheet[1]) > self::TOLERANCE;
        }

        if (!$changed) {
            return false;
        }

        $blankFile = $outputFile . '.folhas.pdf';

        try {
            self::blank($blankFile, $sheets);

            $this->process->runQpdf(
                [$blankFile, '--underlay', $inputFile, '--', $outputFile],
                dirname($outputFile),
                allowWarnings: true
            );
        } finally {
            @unlink($blankFile);
        }

        PdfFile::assertCreated($outputFile, 'O PDF em A4 não foi criado.');

        return true;
    }

    /** @param list<array{0: float, 1: float}> $sheets tamanho de cada página em branco */
    private static function blank(string $file, array $sheets): void
    {
        $count   = count($sheets);
        $kids    = implode(' ', array_map(static fn (int $i): string => ($i + 3) . ' 0 R', range(0, $count - 1)));
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', "<< /Type /Pages /Count {$count} /Kids [{$kids}] >>"];

        foreach ($sheets as $sheet) {
            $objects[] = '<< /Type /Page /Parent 2 0 R /Resources << >> /MediaBox [0 0 ' . PdfSyntax::matrix($sheet, 2) . '] >>';
        }

        $pdf     = "%PDF-1.5\n";
        $offsets = [];

        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf      .= ($index + 1) . " 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        file_put_contents($file, $pdf . "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n");
    }
}

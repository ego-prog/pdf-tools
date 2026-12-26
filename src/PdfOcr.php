<?php

declare(strict_types=1);

/**
 * Reconhecimento de texto (OCR) num PDF sem criptografia.
 *
 * Página com texto próprio é aproveitada como está. Passa pelo Tesseract
 * a página sem texto nenhum e a digitalizada (imagem cobrindo boa parte
 * dela e pouco texto, como um carimbo ou rodapé eletrônico).
 */
final class PdfOcr
{
    private const DPI = 300;
    private const MAX_SIDE_PIXELS = 5000;      // página enorme sai em resolução menor
    private const MAX_PAGES = 40;              // páginas reconhecidas por pedido
    private const DEADLINE_SECONDS = 270;      // abaixo do limite do nginx (330 s)
    private const SCAN_COVERAGE = 0.5;         // fração da página ocupada por imagem
    private const SCAN_MAX_CHARS = 600;

    public function __construct(
        private readonly PdfProcess $process,
        private readonly string $tesseract,
        private readonly string $pdftotext,
        private readonly string $pdfinfo,
        private readonly string $pdfimages,
        private readonly string $language = 'por'
    ) {}

    /**
     * Texto de cada página.
     *
     * @return array{pages: int, ocr_pages: list<int>, text: list<string>}
     *         ocr_pages numera a partir de 1
     */
    public function extract(string $file, string $workspace, float $startedAt, bool $ocr = true, bool $layout = true): array
    {
        if (!$ocr) {
            $text = array_map(self::clean(...), array_slice($this->embedded($file, $layout), 0, -1));

            return ['pages' => count($text), 'ocr_pages' => [], 'text' => $text];
        }

        [$text, $sizes, $toRead] = $this->examine($file, $layout);

        foreach ($toRead as $page) {
            $base = $this->recognize($file, $workspace, $page, $sizes[$page], ['txt'], $startedAt);

            $text[$page] = self::clean((string) file_get_contents($base . '.txt'));
            @unlink($base . '.txt');
        }

        return ['pages' => count($text), 'ocr_pages' => $toRead, 'text' => array_values($text)];
    }

    /**
     * Grava em $outputFile o PDF com o texto reconhecido, invisível, sobre
     * as páginas digitalizadas. O conteúdo delas não é refeito.
     *
     * @return list<int> páginas reconhecidas (a partir de 1); vazio = não
     *                   havia o que reconhecer e nada foi gravado
     */
    public function makeSearchable(string $file, string $outputFile, string $workspace, float $startedAt): array
    {
        [, $sizes, $toRead] = $this->examine($file);

        if ($toRead === []) {
            return [];
        }

        $layers = [];

        foreach ($toRead as $page) {
            $layers[] = $this->recognize($file, $workspace, $page, $sizes[$page], ['pdf'], $startedAt) . '.pdf';
        }

        $allLayers = $workspace . '/camadas.pdf';

        $this->process->runQpdf(['--empty', '--pages', ...$layers, '--', $allLayers], $workspace, allowWarnings: true);
        $this->process->runQpdf(
            [$file, '--overlay', $allLayers, '--to=' . implode(',', $toRead), '--from=1-z', '--', $outputFile],
            $workspace,
            allowWarnings: true
        );

        array_map('unlink', [...$layers, $allLayers]);
        PdfFile::assertCreated($outputFile, 'O qpdf não gerou o PDF pesquisável.');

        return $toRead;
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, float>, 2: list<int>}
     *         texto próprio e maior lado (pontos) por página, e as páginas
     *         que precisam de OCR
     */
    private function examine(string $file, bool $layout = true): array
    {
        preg_match_all(
            '/^Page\s+(\d+) size:\s+([\d.]+) x ([\d.]+)/m',
            $this->process->run([$this->pdfinfo, '-f', '1', '-l', '100000', $file]),
            $matches,
            PREG_SET_ORDER
        );

        if ($matches === []) {
            throw new RuntimeException('O pdfinfo não informou as páginas do PDF.');
        }

        $plain = $this->embedded($file, $layout);
        $covered = $this->imageAreas($file);

        $text = $sizes = $toRead = [];

        foreach ($matches as [, $page, $width, $height]) {
            $page         = (int) $page;
            $text[$page]  = self::clean($plain[$page - 1] ?? '');
            $sizes[$page] = max((float) $width, (float) $height);

            $chars   = mb_strlen((string) preg_replace('/\s+/u', '', $text[$page]));
            $scanned = ($covered[$page] ?? 0.0) >= self::SCAN_COVERAGE * (float) $width * (float) $height;

            if ($chars === 0 || ($scanned && $chars < self::SCAN_MAX_CHARS)) {
                $toRead[] = $page;
            }
        }

        if (count($toRead) > self::MAX_PAGES) {
            throw new PdfToolException(
                'too_many_pages',
                'O PDF tem ' . count($toRead) . ' páginas para reconhecer; o máximo por vez é ' . self::MAX_PAGES . '.',
                422,
                ['pages' => count($toRead), 'max_pages' => self::MAX_PAGES]
            );
        }

        return [$text, $sizes, $toRead];
    }

    /**
     * O texto que o PDF já traz. $layout mantém a posição na página (colunas
     * lado a lado); sem ele, sai na ordem de leitura.
     *
     * @return list<string> uma entrada por página e uma vazia no fim
     */
    private function embedded(string $file, bool $layout): array
    {
        return explode("\f", $this->process->run(
            [$this->pdftotext, '-q', ...($layout ? ['-layout'] : []), '-enc', 'UTF-8', $file, '-']
        ));
    }

    /** @return array<int, float> página => área ocupada por imagens, em pontos² */
    private function imageAreas(string $file): array
    {
        $areas = [];

        foreach (explode("\n", $this->process->run([$this->pdfimages, '-q', '-list', $file])) as $line) {
            $columns = preg_split('/\s+/', trim($line)) ?: [];
            $count   = count($columns);

            if ($count < 14 || !ctype_digit($columns[0]) || !in_array($columns[2], ['image', 'stencil'], true)) {
                continue;
            }

            // As duas colunas de resolução são a 4ª e a 3ª do fim.
            $horizontal = (float) $columns[$count - 4];
            $vertical   = (float) $columns[$count - 3];

            if ($horizontal > 0 && $vertical > 0) {
                $page         = (int) $columns[0];
                $areas[$page] = ($areas[$page] ?? 0.0)
                    + ((int) $columns[3] * 72 / $horizontal) * ((int) $columns[4] * 72 / $vertical);
            }
        }

        return $areas;
    }

    /**
     * Desenha a página e a passa pelo Tesseract.
     *
     * @param list<string> $outputs "txt" e/ou "pdf" (só o texto, invisível)
     * @return string caminho dos arquivos gerados, sem a extensão
     */
    private function recognize(
        string $file,
        string $workspace,
        int $page,
        float $longestSide,
        array $outputs,
        float $startedAt
    ): string {
        $dpi   = (int) max(72, min(self::DPI, floor(self::MAX_SIDE_PIXELS * 72 / max(1.0, $longestSide))));
        $base  = $workspace . '/ocr-' . $page;
        $image = $base . '.png';

        $this->process->run([
            $this->process->ghostscript(),
            '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE',
            '-sDEVICE=pnggray', '-r' . $dpi, '-dUseCropBox',
            '-dFirstPage=' . $page, '-dLastPage=' . $page,
            '-sOutputFile=' . $image,
            $file,
        ], timeoutSeconds: self::remaining($startedAt));

        // psm 1: acha a orientação sozinho (página digitalizada de lado).
        $this->process->run([
            $this->tesseract, $image, $base,
            '-l', $this->language, '--psm', '1', '--dpi', (string) $dpi,
            '-c', 'textonly_pdf=1',
            ...$outputs,
        ], timeoutSeconds: self::remaining($startedAt));

        @unlink($image);

        return $base;
    }

    private static function remaining(float $startedAt): int
    {
        $remaining = (int) floor($startedAt + self::DEADLINE_SECONDS - microtime(true));

        if ($remaining < 5) {
            throw new PdfToolException('timeout', 'Não houve tempo para reconhecer o texto de todas as páginas.', 504);
        }

        return $remaining;
    }

    private static function clean(string $text): string
    {
        return trim(mb_scrub(str_replace("\f", '', $text), 'UTF-8'));
    }
}

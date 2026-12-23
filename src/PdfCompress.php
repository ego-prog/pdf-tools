<?php

declare(strict_types=1);

final class PdfCompress
{
    private const LEVELS = [
        'baixa' => 150,
        'media' => 100,
        'alta'  => 72,
    ];

    /**
     * Resoluções tentadas, em ordem, quando o PDF passa do limite de
     * tamanho. 72 dpi é o piso: abaixo disso documentos digitalizados
     * ficam ilegíveis.
     */
    private const LIMIT_STEPS = [150, 125, 100, 85, 72];

    /**
     * Tempo total (segundos, desde o início da operação) para as tentativas
     * de caber no limite. Fica abaixo do request_terminate_timeout do pool
     * (330 s), para responder com erro antes de o PHP-FPM matar o processo.
     */
    private const LIMIT_DEADLINE_SECONDS = 270;

    public function __construct(
        private readonly PdfProcess $process
    ) {
    }

    public function compress(
        string $inputFile,
        string $outputFile,
        string $level = 'media'
    ): void {
        if (!isset(self::LEVELS[$level])) {
            throw new PdfToolException(
                'invalid_request',
                'Nível de compactação inválido. Use: '
                    . implode(', ', array_keys(self::LEVELS)) . '.'
            );
        }

        $this->compressToResolution($inputFile, $outputFile, self::LEVELS[$level]);
    }

    /**
     * Compacta com resolução cada vez menor até o arquivo caber no limite.
     * Os intermediários ficam na pasta da entrada.
     *
     * @param float $startedAt microtime(true) do início da operação
     * @return array{0: string, 1: ?int} [arquivo que cabe, resolução usada];
     *                                   a própria entrada e null se já cabia
     */
    public function fitWithin(string $inputFile, int $maxBytes, float $startedAt): array
    {
        $smallest = PdfFile::size($inputFile);

        if ($smallest <= $maxBytes) {
            return [$inputFile, null];
        }

        $deadline = $startedAt + self::LIMIT_DEADLINE_SECONDS;
        $previous = null;

        foreach (self::LIMIT_STEPS as $resolution) {
            $remaining = (int) floor($deadline - microtime(true));

            if ($remaining < 5) {
                throw new PdfToolException(
                    'timeout',
                    'Não houve tempo para compactar o PDF até o tamanho máximo.',
                    504
                );
            }

            $attempt = dirname($inputFile) . '/compactado-' . $resolution . '.pdf';

            $this->compressToResolution($inputFile, $attempt, $resolution, $remaining);

            // Só a tentativa atual fica no workspace (em memória).
            if ($previous !== null) {
                @unlink($previous);
            }

            $previous = $attempt;
            $size     = PdfFile::size($attempt);
            $smallest = min($smallest, $size);

            if ($size <= $maxBytes) {
                return [$attempt, $resolution];
            }
        }

        throw new PdfToolException(
            'size_limit_exceeded',
            sprintf(
                'Mesmo com a compactação máxima (72 dpi) o PDF ficou com %s, acima do limite de %s.',
                self::megabytes($smallest),
                self::megabytes($maxBytes)
            ),
            422,
            ['max_bytes' => $maxBytes, 'smallest_bytes' => $smallest]
        );
    }

    /**
     * Reduz as imagens para no máximo $resolution dpi.
     *
     * @param ?int $timeoutSeconds limite desta execução (menor que o padrão)
     */
    private function compressToResolution(
        string $inputFile,
        string $outputFile,
        int $resolution,
        ?int $timeoutSeconds = null
    ): void {
        PdfFile::assertValidInput($inputFile);
        PdfFile::assertOutput($outputFile, [$inputFile]);

        $command = [
            $this->process->ghostscript(),
            '-q',
            '-dBATCH',
            '-dNOPAUSE',
            '-dSAFER',
            '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.5',
            '-dDetectDuplicateImages=true',
            '-dCompressFonts=true',

            // Por padrão o Ghostscript só reduz imagens acima de 1,5× a
            // resolução pedida e copia JPEGs sem recomprimir: um PDF
            // digitalizado a 100 dpi não encolhia em nenhum nível.
            '-dPassThroughJPEGImages=false',

            // JPEG sempre: o filtro automático às vezes escolhe compressão
            // sem perdas e o arquivo fica maior que o original.
            '-dAutoFilterColorImages=false',
            '-dColorImageFilter=/DCTEncode',
            '-dAutoFilterGrayImages=false',
            '-dGrayImageFilter=/DCTEncode',
        ];

        foreach (['Color', 'Gray', 'Mono'] as $type) {
            $command[] = "-dDownsample{$type}Images=true";
            $command[] = "-d{$type}ImageResolution={$resolution}";
            $command[] = "-d{$type}ImageDownsampleThreshold=1.0";
        }

        $command[] = '-sOutputFile=' . $outputFile;
        $command[] = $inputFile;

        $output = $this->process->run($command, timeoutSeconds: $timeoutSeconds);

        $this->assertInputWasRead($output);

        PdfFile::assertCreated($outputFile, 'O PDF compactado não foi criado corretamente.');
    }

    /**
     * O Ghostscript termina com exit 0 mesmo quando não consegue abrir o
     * arquivo (PDF protegido, PDF corrompido), gerando um PDF em branco.
     * Por isso a saída precisa ser inspecionada.
     */
    private function assertInputWasRead(string $output): void
    {
        if (str_contains($output, 'requires a password')) {
            throw new PasswordRequiredException([0]);
        }

        if (
            str_contains($output, "Couldn't initialise file")
            || str_contains($output, 'No pages will be processed')
        ) {
            error_log('Ghostscript não leu o PDF: ' . $output);

            throw new PdfToolException(
                'invalid_pdf',
                'Não foi possível ler o PDF. Verifique se o arquivo não está corrompido.',
                422,
                ['indices' => [0]]
            );
        }
    }

    private static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
    }
}

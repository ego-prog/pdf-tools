<?php

declare(strict_types=1);

/**
 * Verificações de arquivo compartilhadas pelo upload e pelas operações.
 */
final class PdfFile
{
    // Leitores de PDF (Acrobat, qpdf, gs) aceitam o cabeçalho %PDF- em
    // qualquer posição dentro do primeiro 1 KB; alguns geradores gravam
    // bytes antes dele.
    private const HEADER_SEARCH_BYTES = 1024;

    /**
     * Verifica pelos bytes iniciais (%PDF-). É mais confiável do que
     * mime_content_type(), que pode retornar application/x-pdf ou
     * application/octet-stream em PDFs válidos.
     */
    public static function hasPdfHeader(string $path): bool
    {
        return str_contains((string) self::start($path, self::HEADER_SEARCH_BYTES), '%PDF-');
    }

    /**
     * Tipo do arquivo pelos bytes iniciais: pdf, jpeg, png ou null.
     */
    public static function kind(string $path): ?string
    {
        $start = self::start($path, 8);

        if ($start === null) {
            return null;
        }

        return match (true) {
            str_starts_with($start, "\xFF\xD8\xFF")        => 'jpeg',
            $start === "\x89PNG\r\n\x1A\n"             => 'png',
            self::hasPdfHeader($path)                    => 'pdf',
            default                                      => null,
        };
    }

    /**
     * Garante que um arquivo de entrada existe, pode ser lido e é PDF.
     *
     * Os arquivos chegam aqui já validados pelo PdfUpload; uma falha
     * indica erro interno, não do usuário.
     */
    public static function assertValidInput(string $path): void
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(
                "Arquivo não encontrado: {$path}"
            );
        }

        if (!is_readable($path)) {
            throw new InvalidArgumentException(
                "Arquivo não pode ser lido: {$path}"
            );
        }

        if (!self::hasPdfHeader($path)) {
            throw new InvalidArgumentException(
                "O arquivo não é um PDF válido: {$path}"
            );
        }
    }

    /** Tamanho atual do arquivo, em bytes (sem o cache do PHP). */
    public static function size(string $path): int
    {
        clearstatcache(true, $path);

        return (int) filesize($path);
    }

    /**
     * Garante que a ferramenta externa pode gravar a saída: a pasta existe
     * e nenhuma entrada seria sobrescrita.
     *
     * @param list<string> $inputFiles
     */
    public static function assertOutput(string $outputFile, array $inputFiles): void
    {
        $directory = dirname($outputFile);

        if (!is_dir($directory)) {
            throw new RuntimeException("Diretório de saída não existe: {$directory}");
        }

        $output = realpath($outputFile);

        if ($output !== false && in_array($output, array_map('realpath', $inputFiles), true)) {
            throw new InvalidArgumentException(
                'O arquivo de entrada e o arquivo de saída devem ser diferentes.'
            );
        }
    }

    /** Confere que a ferramenta externa gravou mesmo o arquivo. */
    public static function assertCreated(string $path, string $message): void
    {
        if (!is_file($path) || self::size($path) === 0) {
            throw new RuntimeException($message);
        }
    }

    /** Primeiros bytes do arquivo; null se não puder ser aberto. */
    private static function start(string $path, int $bytes): ?string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        $start = (string) fread($handle, $bytes);
        fclose($handle);

        return $start;
    }
}

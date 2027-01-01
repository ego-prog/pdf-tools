<?php

declare(strict_types=1);

/**
 * Falha de um processo externo (qpdf/gs). Carrega a saída bruta para
 * diagnóstico — nunca deve ser exibida diretamente ao usuário.
 */
final class PdfProcessException extends RuntimeException
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output
    ) {
        parent::__construct(
            "Falha ao executar PDF Tools (exit {$exitCode}).\n{$output}"
        );
    }

    /**
     * Falha do qpdf como erro com código. Ele cita o arquivo problemático na saída
     * ("qpdf: <caminho>: invalid password"), o que permite apontar qual dos arquivos falhou.
     *
     * @param array<int, string> $inputFiles Índice do arquivo => caminho
     */
    public function toToolException(array $inputFiles): PdfToolException
    {
        $indices = [];

        foreach ($inputFiles as $index => $inputFile) {
            if (str_contains($this->output, $inputFile . ':')) {
                $indices[] = $index;
            }
        }

        if (str_contains($this->output, 'invalid password')) {
            return new PdfToolException(
                'invalid_password',
                count($inputFiles) > 1
                    ? 'A senha informada para os arquivos destacados está incorreta.'
                    : 'A senha informada está incorreta.',
                422,
                ['indices' => $indices]
            );
        }

        error_log('qpdf falhou: ' . $this->getMessage());

        return new PdfToolException(
            'invalid_pdf',
            'Não foi possível processar o PDF. Verifique se o arquivo não está corrompido.',
            422,
            ['indices' => $indices]
        );
    }
}

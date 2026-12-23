<?php

declare(strict_types=1);

final class PdfUpload
{
    private const MAX_SIZE = 100 * 1024 * 1024;  // 100 MB

    /**
     * Valida e move o upload para o workspace.
     *
     * @param string       $name   nome sem extensão (ex.: "entrada-0")
     * @param list<string> $accept tipos aceitos: pdf, jpeg, png
     * @return string caminho gravado, com a extensão do tipo detectado
     */
    public function save(
        array $file,
        string $destinationDirectory,
        string $name,
        array $accept = ['pdf']
    ): string {
        $kind = $this->validateUpload($file, $accept);

        if (!is_dir($destinationDirectory)) {
            throw new RuntimeException(
                "Diretório de destino não existe: {$destinationDirectory}"
            );
        }

        if (!is_writable($destinationDirectory)) {
            throw new RuntimeException(
                "Diretório de destino não permite gravação: {$destinationDirectory}"
            );
        }

        // basename: defesa em profundidade contra path traversal.
        $destination = $destinationDirectory . '/' . basename($name) . '.' . match ($kind) {
            'jpeg'  => 'jpg',
            default => $kind,
        };

        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException(
                'Não foi possível mover o arquivo enviado.'
            );
        }

        return $destination;
    }

    /** @return string tipo detectado (pdf, jpeg ou png) */
    private function validateUpload(array $file, array $accept): string
    {
        if (!isset(
            $file['error'],
            $file['tmp_name'],
            $file['name'],
            $file['size']
        )) {
            throw new PdfToolException(
                'invalid_request',
                'Dados de upload inválidos.'
            );
        }

        if (
            $file['error'] === UPLOAD_ERR_INI_SIZE
            || $file['error'] === UPLOAD_ERR_FORM_SIZE
        ) {
            throw self::tooLarge();
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new PdfToolException(
                'upload_failed',
                'Falha no upload do arquivo. Código: ' . $file['error']
            );
        }

        if (!is_int($file['size'])) {
            throw new PdfToolException(
                'invalid_request',
                'Tamanho do arquivo inválido.'
            );
        }

        if ($file['size'] > self::MAX_SIZE) {
            throw self::tooLarge();
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            throw new PdfToolException(
                'invalid_request',
                'O arquivo informado não é um upload HTTP válido.'
            );
        }

        if (!is_readable($file['tmp_name'])) {
            throw new InvalidArgumentException(
                'O arquivo enviado não pode ser lido.'
            );
        }

        $kind = PdfFile::kind($file['tmp_name']);

        if ($kind === null || !in_array($kind, $accept, true)) {
            throw match (true) {
                $accept === ['pdf'] => new PdfToolException('invalid_pdf', 'Somente arquivos PDF são aceitos.'),
                in_array('pdf', $accept, true) => new PdfToolException('invalid_file', 'Somente arquivos PDF, JPG ou PNG são aceitos.'),
                default => new PdfToolException('invalid_image', 'Somente imagens JPG ou PNG são aceitas.'),
            };
        }

        return $kind;
    }

    private static function tooLarge(): PdfToolException
    {
        return new PdfToolException(
            'file_too_large',
            'Arquivo excede o limite de ' . intdiv(self::MAX_SIZE, 1024 * 1024) . ' MB.',
            413
        );
    }
}

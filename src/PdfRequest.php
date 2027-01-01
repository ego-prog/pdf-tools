<?php

declare(strict_types=1);

/**
 * Leitura validada da requisição HTTP ($_POST / $_FILES).
 *
 * Garante tipos corretos antes de chegar ao PdfService: um campo
 * enviado como array onde se espera texto vira erro 400, não TypeError.
 */
final class PdfRequest
{
    /**
     * Recusa o que o PHP descartaria sem avisar: acima de post_max_size
     * somem $_POST e $_FILES; acima de max_file_uploads somem os arquivos
     * excedentes, e o resultado sairia sem eles.
     */
    public static function assertBodyReceived(): void
    {
        $warning = error_get_last()['message'] ?? '';

        if (str_contains($warning, 'Maximum number of allowable file uploads')) {
            throw new PdfToolException(
                'invalid_request',
                'Envie no máximo ' . (int) ini_get('max_file_uploads') . ' arquivos por vez.'
            );
        }

        if (
            empty($_POST)
            && empty($_FILES)
            && ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0)) > 0
        ) {
            throw new PdfToolException(
                'file_too_large',
                'O upload excede o tamanho máximo permitido pelo servidor.',
                413
            );
        }
    }

    /**
     * Lugar do carimbo da assinatura: stamp_page (a partir de 1), stamp_x e stamp_y (canto superior
     * esquerdo, em fração de 0 a 1 da página). Sem stamp_page, null.
     *
     * @return array{page: int, x: float, y: float}|null
     */
    public static function stampPlace(): ?array
    {
        $page = self::string('stamp_page');

        if ($page === '') {
            return null;
        }

        $x = self::string('stamp_x');
        $y = self::string('stamp_y');

        foreach ([$x, $y] as $value) {
            if (!is_numeric($value) || (float) $value < 0 || (float) $value > 1) {
                throw new PdfToolException('invalid_request', 'O lugar do carimbo é inválido.');
            }
        }

        if (!ctype_digit($page) || (int) $page < 1) {
            throw new PdfToolException('invalid_request', 'A página do carimbo é inválida.');
        }

        return ['page' => (int) $page, 'x' => (float) $x, 'y' => (float) $y];
    }

    public static function string(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $default;

        if (!is_string($value)) {
            throw new PdfToolException(
                'invalid_request',
                "O campo \"{$key}\" deve ser um texto."
            );
        }

        return $value;
    }

    /**
     * Tamanho máximo em bytes (inteiro positivo). Ausente ou vazio = sem limite.
     */
    public static function maxBytes(string $key): ?int
    {
        $value = trim(self::string($key));

        if ($value === '') {
            return null;
        }

        $bytes = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($bytes === false) {
            throw new PdfToolException(
                'invalid_request',
                "O campo \"{$key}\" deve ser um número inteiro de bytes maior que zero."
            );
        }

        return $bytes;
    }

    /**
     * Campo que pode vir sozinho ou em lista (ex.: senhas a tentar).
     *
     * @return list<string>
     */
    public static function strings(string $key, int $limit): array
    {
        $values = array_values((array) ($_POST[$key] ?? []));

        if (count($values) > $limit || $values !== array_filter($values, 'is_string')) {
            throw new PdfToolException(
                'invalid_request',
                "O campo \"{$key}\" deve ter até {$limit} textos."
            );
        }

        return $values;
    }

    /**
     * Campo em lista que acompanha os arquivos (ex.: password[] de pdf[]).
     *
     * @return array<int, string> posição do arquivo => valor; um índice
     *                            enviado sozinho (password[4]) vale para o
     *                            arquivo daquele índice
     */
    public static function stringList(string $key, string $filesField): array
    {
        $values = $_POST[$key] ?? [];

        if (!is_array($values)) {
            throw new PdfToolException(
                'invalid_request',
                "O campo \"{$key}\" deve ser uma lista."
            );
        }

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new PdfToolException(
                    'invalid_request',
                    "O campo \"{$key}\" deve conter apenas textos."
                );
            }
        }

        $fileKeys = array_keys((array) ($_FILES[$filesField]['name'] ?? []));

        // Índices que não são os dos arquivos: vale a ordem de envio.
        if (array_diff_key($values, array_flip($fileKeys)) !== []) {
            return array_values($values);
        }

        $aligned = [];

        foreach ($fileKeys as $position => $fileKey) {
            if (isset($values[$fileKey])) {
                $aligned[$position] = $values[$fileKey];
            }
        }

        return $aligned;
    }

    /**
     * Uploads de um campo, aceitando tanto "pdf" quanto "pdf[]".
     *
     * @return list<array> Itens no formato de um único $_FILES
     */
    public static function uploads(string $field): array
    {
        if (!isset($_FILES[$field]['name'])) {
            throw new PdfToolException(
                'invalid_request',
                $field === 'image' ? 'Nenhuma imagem enviada.' : 'Nenhum PDF enviado.'
            );
        }

        $raw = $_FILES[$field];

        if (!is_array($raw['name'])) {
            return [$raw];
        }

        $files = [];

        foreach (array_keys($raw['name']) as $index) {
            $files[] = [
                'name'     => $raw['name'][$index],
                'type'     => $raw['type'][$index] ?? '',
                'tmp_name' => $raw['tmp_name'][$index] ?? '',
                'error'    => $raw['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $raw['size'][$index] ?? 0,
            ];
        }

        return $files;
    }

    public static function singleUpload(string $field): array
    {
        $files = self::uploads($field);

        if (count($files) !== 1) {
            throw new PdfToolException(
                'invalid_request',
                'Envie apenas um arquivo PDF.'
            );
        }

        return $files[0];
    }
}

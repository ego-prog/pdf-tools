<?php

declare(strict_types=1);

/**
 * Certificado digital (ICP-Brasil) de uma assinatura: titular (nome e CPF ou
 * CNPJ) e descrição (tipo, autoridade certificadora e validade).
 */
final class PdfCertificate
{
    /**
     * Titular do certificado do signatário no CMS: nome (CN) e CPF ou CNPJ.
     *
     * O documento vem dos campos ICP-Brasil do certificado (otherName no
     * subjectAltName): 2.16.76.1.3.1 no e-CPF (nascimento + CPF + ...) e
     * 2.16.76.1.3.3 no e-CNPJ (CNPJ). Sem eles, tenta o formato
     * "NOME:CPF" no CN.
     *
     * No e-CNPJ vale a pessoa responsável, se o certificado trouxer o nome
     * (2.16.76.1.3.2) e o CPF (2.16.76.1.3.4, nascimento + CPF + ...); sem
     * um dos dois, ficam a empresa e o CNPJ.
     *
     * @return array{0: string, 1: string, 2: bool, 3: string} [nome, "CPF 123.456.789-01" ou "CNPJ ..." ou "",
     *         é o responsável do e-CNPJ: o nome prevalece sobre o /Name do PDF, descrição (describe())]
     */
    public static function holder(string $cms): array
    {
        if (strlen($cms) < 4 || $cms[0] !== "\x30" || !function_exists('openssl_pkcs7_read')) {
            return ['', '', false, ''];
        }

        // /Contents vem completado com zeros até o tamanho reservado. Não
        // dá para recortar: no CMS em BER de tamanho indefinido (30 80 ...)
        // o fim é marcado justamente por zeros. O OpenSSL ignora o excesso.
        $pem = "-----BEGIN PKCS7-----\n" . chunk_split(base64_encode($cms), 64, "\n")
            . "-----END PKCS7-----\n";

        $certificates = [];

        if (!@openssl_pkcs7_read($pem, $certificates)) {
            while (openssl_error_string() !== false) {
                // Descarta erros acumulados do OpenSSL.
            }

            return ['', '', false, ''];
        }

        $parsed = [];

        foreach ($certificates as $certificate) {
            $info = @openssl_x509_parse($certificate);

            if (is_array($info)) {
                $parsed[] = ['info' => $info, 'pem' => $certificate];
            }
        }

        // O certificado do signatário é o que não emitiu nenhum dos
        // outros (a cadeia pode vir junto no CMS).
        foreach ($parsed as $index => $certificate) {
            foreach ($parsed as $otherIndex => $other) {
                if ($otherIndex !== $index && ($other['info']['issuer'] ?? []) === ($certificate['info']['subject'] ?? [])) {
                    continue 2;
                }
            }

            $commonName = $certificate['info']['subject']['CN'] ?? '';
            $commonName = is_array($commonName) ? (string) reset($commonName) : (string) $commonName;

            $der = (string) base64_decode(
                preg_replace('/-----[A-Z ]+-----|\s+/', '', $certificate['pem']) ?? ''
            );

            $cpf  = substr(self::icpBrasilField($der, 1), 8, 11);
            $cnpj = substr(self::icpBrasilField($der, 3), 0, 14);

            if (preg_match('/^(.*?)\s*:\s*(\d{11}|\d{14})\s*$/', $commonName, $match)) {
                $commonName = $match[1];

                if (strlen($match[2]) === 11) {
                    $cpf = self::validNumber($cpf, 11) ? $cpf : $match[2];
                } else {
                    $cnpj = self::validNumber($cnpj, 14) ? $cnpj : $match[2];
                }
            }

            $responsible = false;

            if (!self::validNumber($cpf, 11) && self::validNumber($cnpj, 14)) {
                $personName = self::clean(self::utf8(self::icpBrasilField($der, 2)));
                $personCpf  = substr(self::icpBrasilField($der, 4), 8, 11);

                if ($personName !== '' && self::validNumber($personCpf, 11)) {
                    [$commonName, $cpf, $responsible] = [$personName, $personCpf, true];
                }
            }

            // Espaço inseparável: "CPF" e o número ficam na mesma linha.
            $document = match (true) {
                self::validNumber($cpf, 11)  => "CPF\u{A0}" . preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $cpf),
                self::validNumber($cnpj, 14) => "CNPJ\u{A0}" . preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $cnpj),
                default                      => '',
            };

            return [self::clean($commonName), $document, $responsible, self::describe($certificate['pem'])];
        }

        return ['', '', false, ''];
    }

    /**
     * "certificado e-CPF A3 (ICP-Brasil), emitido por AC Exemplo, válido até 10/05/2028", a partir do certificado
     * em PEM; partes ausentes são omitidas. Vazio se o certificado for ilegível. O tipo (A1 a A4) vem da política
     * ICP-Brasil 2.16.76.1.2.N. e-CPF e e-CNPJ só existem na ICP-Brasil; o do gov.br sai apenas como
     * "certificado gov.br". De certificado autoassinado não se cita o emissor (é o próprio titular).
     */
    public static function describe(string $pem): string
    {
        $info = @openssl_x509_parse($pem);

        while (openssl_error_string() !== false) {
            // Descarta erros acumulados do OpenSSL.
        }

        if (!is_array($info)) {
            return '';
        }

        $first  = static fn (mixed $value): string => self::clean((string) (is_array($value) ? reset($value) : $value));
        $der    = (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem) ?? '');
        $common = $first($info['subject']['CN'] ?? '');
        $policy = (string) ($info['extensions']['certificatePolicies'] ?? '');

        if (str_contains($first($info['issuer']['CN'] ?? ''), 'Governo Federal do Brasil')) {
            return 'certificado gov.br';
        }

        $isIcp  = in_array('ICP-Brasil', (array) ($info['issuer']['O'] ?? []), true) || str_contains($policy, '2.16.76.1.2.');
        $holder = match (true) {
            !$isIcp => '',
            self::validNumber(substr(self::icpBrasilField($der, 3), 0, 14), 14) || preg_match('/:\s*\d{14}$/', $common) === 1 => 'e-CNPJ',
            self::validNumber(substr(self::icpBrasilField($der, 1), 8, 11), 11) || preg_match('/:\s*\d{11}$/', $common) === 1 => 'e-CPF',
            default => '',
        };
        $type   = preg_match('/\b2\.16\.76\.1\.2\.([1-4])\./', $policy, $match) ? 'A' . $match[1] : '';
        $icp    = in_array('ICP-Brasil', (array) ($info['issuer']['O'] ?? []), true) ? '(ICP-Brasil)' : '';
        $kind   = implode(' ', array_filter(['certificado', $holder, $type, $icp]));

        $issuer = ($info['issuer'] ?? []) === ($info['subject'] ?? []) ? 'autoassinado' : $first($info['issuer']['CN'] ?? '');
        $issuer = match ($issuer) {
            ''             => '',
            'autoassinado' => $issuer,
            default        => 'emitido por ' . $issuer,
        };
        $until  = isset($info['validTo_time_t'])
            ? 'válido até ' . (new DateTime('@' . $info['validTo_time_t']))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y')
            : '';

        return implode(', ', array_filter([$kind, $issuer, $until]));
    }

    /**
     * Conteúdo do otherName ICP-Brasil 2.16.76.1.3.$field no certificado
     * (DER). Estrutura: OID, [0] { OCTET STRING | PrintableString | UTF8String }.
     */
    private static function icpBrasilField(string $der, int $field): string
    {
        $oid    = "\x06\x05\x60\x4C\x01\x03" . chr($field);
        $offset = strpos($der, $oid);

        if ($offset === false) {
            return '';
        }

        $position = $offset + strlen($oid);

        if (($der[$position] ?? '') !== "\xA0") {
            return '';
        }

        $position = self::skipLength($der, $position + 1);

        if ($position === null || !in_array($der[$position] ?? '', ["\x04", "\x13", "\x0C"], true)) {
            return '';
        }

        $start = self::skipLength($der, $position + 1);

        if ($start === null) {
            return '';
        }

        $lengthByte = ord($der[$position + 1]);
        $length     = $lengthByte < 0x80
            ? $lengthByte
            : (int) hexdec(bin2hex(substr($der, $position + 2, $lengthByte & 0x7F)));

        return substr($der, $start, $length);
    }

    /** Campos ICP-Brasil com acento podem vir em ISO-8859-1. */
    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
    }

    /** Posição logo após o campo de tamanho DER que começa em $position. */
    private static function skipLength(string $der, int $position): ?int
    {
        if (!isset($der[$position])) {
            return null;
        }

        $byte = ord($der[$position]);

        return $byte < 0x80 ? $position + 1 : $position + 1 + ($byte & 0x7F);
    }

    /** Só dígitos, no tamanho certo, e não tudo zero (campo não preenchido). */
    private static function validNumber(string $number, int $length): bool
    {
        return preg_match('/^\d{' . $length . '}$/', $number) === 1 && trim($number, '0') !== '';
    }

    /** Texto numa linha só, com até 80 caracteres. */
    public static function clean(string $text): string
    {
        $text = trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? '');

        return mb_strlen($text) > 80 ? rtrim(mb_substr($text, 0, 79)) . '…' : $text;
    }
}

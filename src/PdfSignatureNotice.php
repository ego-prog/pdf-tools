<?php

declare(strict_types=1);

/**
 * Substitui assinaturas digitais por um aviso visível.
 *
 * Toda operação que reescreve o PDF invalida a assinatura digital (ela
 * cobre os bytes exatos do original). Em vez de entregar uma cópia com
 * um campo de assinatura inválido, o PDF Tools:
 *
 *   1. remove os campos de assinatura (widget, campo do formulário,
 *      /SigFlags e /Perms);
 *   2. mantém o carimbo original de cada assinatura visível, desenhando
 *      a aparência do widget no conteúdo da página (como ao "achatar" o
 *      formulário);
 *   3. acrescenta uma faixa à borda inferior de cada página, sem cobrir
 *      o conteúdo, com o aviso "Assinado digitalmente no original em
 *      12/03/2026 por Fulano (CPF 123.456.789-01).".
 *
 * Assinatura visível sem aparência utilizável (raro) recebe o aviso no
 * próprio local, no lugar do carimbo que não existe.
 *
 * Data e nome vêm do próprio PDF (/M e /Name do dicionário da assinatura,
 * ou o titular do certificado no CMS); o CPF/CNPJ vem do certificado. O
 * arquivo original não é alterado.
 */
final class PdfSignatureNotice
{
    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /**
     * Grava em $outputFile a cópia com os avisos, se o PDF tiver
     * assinatura digital. Senha só para PDFs que exigem senha para abrir;
     * a cópia sai sem criptografia.
     *
     * $text: texto do chamador para a faixa, no lugar do aviso padrão
     * (vazio = padrão).
     *
     * $forA4: o resultado ainda vai para folhas A4 (PdfA4); em página que
     * será reduzida, a faixa é desenhada maior para continuar legível.
     *
     * @return int Número de assinaturas encontradas. 0 = PDF sem
     *             assinatura; nada é gravado.
     */
    public function apply(string $inputFile, string $outputFile, string $password = '', string $text = '', bool $forA4 = false): int
    {
        $workDirectory = dirname($outputFile);
        $text          = self::callerText($text);

        $jsonFile   = $outputFile . '.json';
        $updateFile = $outputFile . '.update.json';

        try {
            [$objects, $pages, $widgets, $signatures] = (new PdfSignatureReader($this->process))->read($inputFile, $jsonFile, $password);

            if ($signatures === []) {
                return 0;
            }

            (new PdfSignatureRemoval())->remove($objects, $pages, $widgets);
            (new PdfSignatureStamp())->draw($objects, $pages, $widgets, $signatures, $text, $forA4);

            file_put_contents($updateFile, $objects->updateJson());

            $this->process->runQpdf(
                [
                    ...PdfProcess::inputArguments($inputFile, $password),
                    '--decrypt',
                    '--update-from-json=' . $updateFile,
                    $outputFile,
                ],
                $workDirectory,
                allowWarnings: true
            );
        } finally {
            @unlink($jsonFile);
            @unlink($updateFile);
        }

        PdfFile::assertCreated($outputFile, 'A cópia com o aviso de assinatura não foi criada.');

        return count($signatures);
    }

    /** Texto do chamador numa linha só, sem controles, com até 300 caracteres. */
    private static function callerText(string $text): string
    {
        return trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '', 0, 300));
    }

    /**
     * Só lê as assinaturas, sem gravar nada (rota de informações).
     *
     * @param string $workFile caminho livre no workspace para o JSON do qpdf
     * @return list<array{name: string, document: string, date: string, visible: bool}>
     *         date em AAAA-MM-DD; document "CPF 123.456.789-01", "CNPJ ..." ou ""
     */
    public function inspect(string $inputFile, string $workFile, string $password = ''): array
    {
        [, , $widgets, $signatures] = (new PdfSignatureReader($this->process))->read($inputFile, $workFile, $password);

        $result = [];

        foreach ($signatures as $ref => $signature) {
            $visible = false;

            foreach ($widgets as $widget) {
                $visible = $visible || ($widget['signature'] === $ref && $widget['visible']);
            }

            $result[] = [
                'name'     => $signature['name'],
                'document' => str_replace("\u{A0}", ' ', $signature['document']),
                'date'     => preg_replace('#^(\d{2})/(\d{2})/(\d{4})$#', '$3-$2-$1', $signature['date']) ?? '',
                'visible'  => $visible,
            ];
        }

        return $result;
    }
}

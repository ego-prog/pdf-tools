<?php

declare(strict_types=1);

/**
 * Assinatura digital com a chave fora do servidor (token A3), em duas etapas:
 *
 *  1. prepare(): reduz cada página, sem mudar o tamanho da folha, escreve o texto
 *     do chamador deitado na margem direita (e, com o certificado, uma segunda linha
 *     com tipo, autoridade certificadora e validade) e reserva o espaço da assinatura;
 *  2. finish(): encaixa no espaço reservado a assinatura (CMS destacado) que o
 *     chamador obteve sobre o intervalo do /ByteRange, e confere com o pdfsig.
 *
 * Com o lugar do carimbo informado, no lugar da margem vai um carimbo retangular
 * (PdfSignBox) na página escolhida, e nenhuma página é reduzida.
 *
 * O PDF Tools nunca vê a chave nem o PIN, e não guarda nada entre as etapas.
 */
final class PdfSign
{
    /** Espaço reservado para a assinatura, em bytes (certificado ICP-Brasil com a cadeia cabe com folga). */
    public const RESERVED = 32768;

    /** Pontos reservados à direita de cada página para o texto (a A4 tem 595 de largura). */
    private const MARGIN = 30.0;
    private const FONT = '/PdfToolsAssina';

    public function __construct(
        private readonly PdfProcess $process,
        private readonly string $pdfsig = '/usr/bin/pdfsig'
    ) {}

    public function prepare(string $inputFile, string $outputFile, string $workspace, string $text, string $name, string $certificate = '', ?array $place = null): void
    {
        $about = $certificate !== '' ? self::certificateLine($certificate) : '';
        $lines = array_values(array_filter([self::line($text), $about]));
        $now   = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));

        if (PdfSignatureNotice::isSigned($inputFile)) {
            throw new PdfToolException('already_signed', 'O PDF já tem assinatura, e reduzir as páginas a invalidaria.');
        }

        // Anotações viram conteúdo da página: senão ficariam fora do lugar depois da redução.
        // Formulário preenchido sem aparência (NeedAppearances) precisa ganhá-la antes, ou o valor se perde.
        $flatFile = $workspace . '/plano.pdf';
        $formFile = $this->withFormEncoding($inputFile, $workspace);
        $this->process->runQpdf([$formFile, '--generate-appearances', '--flatten-annotations=all', '--decrypt', $flatFile], $workspace, allowWarnings: true);

        [$objects, $pages] = PdfPages::read($this->process, $flatFile, $workspace . '/plano.json');

        if ($pages === []) {
            throw new PdfToolException('invalid_pdf', 'O PDF não tem páginas.');
        }

        $fontRef = $objects->add((object) [
            '/Type'     => '/Font',
            '/Subtype'  => '/Type1',
            '/BaseFont' => '/Helvetica',
            '/Encoding' => '/WinAnsiEncoding',
        ]);
        if ($place === null) {
            $encoded = array_map(PdfHelvetica::encode(...), $lines);

            foreach ($pages as $page) {
                $this->stamp($objects, $page, $encoded, $fontRef);
            }

            $this->addSignatureField($objects, $pages[0]['ref'], self::line($name), $now);
        } else {
            $page = $pages[$place['page'] - 1] ?? throw new PdfToolException('invalid_request', 'A página escolhida para o carimbo não existe no PDF.');
            [$form, $rect] = PdfSignBox::create($objects, $page, $fontRef, self::boxMark($about), self::boxLines($name, $now), $place['x'], $place['y']);
            $this->addSignatureField($objects, $page['ref'], self::line($name), $now, $form, $rect);
        }

        $updatedFile = $workspace . '/com-campo.pdf';
        PdfPages::write($this->process, $objects, $flatFile, $updatedFile);

        // Sem fluxos de objetos: o dicionário da assinatura precisa ficar em texto no arquivo.
        $this->process->runQpdf([$updatedFile, '--object-streams=disable', $outputFile], $workspace, allowWarnings: true);
        PdfFile::assertCreated($outputFile, 'O PDF para assinar não foi criado.');

        $this->writeByteRange($outputFile);
    }

    public function finish(string $preparedFile, string $outputFile, string $signature): void
    {
        $pdf   = (string) file_get_contents($preparedFile);
        $start = self::placeholder($pdf);

        if ($start === null) {
            throw new PdfToolException('invalid_request', 'O PDF não foi preparado para assinar, ou já está assinado.');
        }

        if ($signature === '' || $signature[0] !== "\x30" || strlen($signature) > self::RESERVED) {
            throw new PdfToolException('invalid_signature', 'A assinatura enviada não é válida ou é grande demais.');
        }

        $hex = str_pad(bin2hex($signature), 2 * self::RESERVED, '0');
        file_put_contents($outputFile, substr_replace($pdf, $hex, $start + 1, 2 * self::RESERVED));

        try {
            $report = $this->process->run([$this->pdfsig, $outputFile]);
        } catch (PdfProcessException) {
            $report = '';
        }

        if (!str_contains($report, 'Signature is Valid') || !str_contains($report, 'Total document signed')) {
            throw new PdfToolException('invalid_signature', 'A assinatura não confere com o arquivo preparado.');
        }
    }

    /**
     * Confere um PDF assinado: exatamente uma assinatura, sobre o arquivo inteiro e íntegra. Não valida a cadeia
     * do certificado nem decide quem pode assinar: isso é de quem chama.
     *
     * @return array{signer: string, issuer_organizations: list<string>} nome sem o CPF (vazio se o certificado
     *         não trouxer) e as organizações do emissor
     */
    public function verify(string $file, string $workspace): array
    {
        $pdf  = (string) file_get_contents($file);
        $fail = static fn (string $message) => throw new PdfToolException('invalid_signature', $message);

        if (preg_match_all('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $matches, PREG_SET_ORDER) !== 1) {
            $fail('O PDF deve ter exatamente uma assinatura.');
        }

        [, $start, $first, $second, $rest] = array_map('intval', $matches[0]);

        if ($start !== 0 || $second <= $first || $second + $rest !== strlen($pdf)) {
            $fail('A assinatura não cobre o arquivo inteiro.');
        }

        if (!preg_match('/^<([0-9a-fA-F]+)>$/', substr($pdf, $first, $second - $first), $hex) || strlen($hex[1]) % 2 !== 0) {
            $fail('A assinatura está ilegível.');
        }

        $cms = (string) hex2bin($hex[1]);

        // Corta o enchimento de zeros depois da estrutura: o tamanho vem no começo dela.
        if (strlen($cms) > 4 && $cms[0] === "\x30" && (ord($cms[1]) & 0x80) !== 0 && ($n = ord($cms[1]) & 0x7F) >= 1 && $n <= 3) {
            $cms = substr($cms, 0, 2 + $n + (int) hexdec(bin2hex(substr($cms, 2, $n))));
        }

        $data        = $workspace . '/assinado.bin';
        $signature   = $workspace . '/assinatura.der';
        $certificate = $workspace . '/signatario.pem';
        file_put_contents($data, substr($pdf, 0, $first) . substr($pdf, $second));
        file_put_contents($signature, $cms);

        $valid = openssl_cms_verify($data, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY,
            $certificate, [], null, null, null, $signature, OPENSSL_ENCODING_DER);

        while (openssl_error_string() !== false) {
            // Descarta erros acumulados do OpenSSL.
        }

        if ($valid !== true) {
            $fail('A assinatura não confere com o conteúdo.');
        }

        $parsed = openssl_x509_parse((string) file_get_contents($certificate)) ?: [];
        $name   = $parsed['subject']['CN'] ?? '';
        $name   = is_array($name) ? (string) end($name) : (string) $name;

        return [
            'signer'               => trim(explode(':', $name)[0]),
            'issuer_organizations' => array_values(array_map('strval', (array) ($parsed['issuer']['O'] ?? []))),
        ];
    }

    /**
     * O qpdf troca por "?" os acentos do valor quando a fonte do formulário não declara a codificação. Nesse caso,
     * devolve uma cópia em que o formulário usa a mesma fonte com WinAnsi; senão, o próprio arquivo. A fonte
     * original não muda, porque as páginas podem usá-la; fontes embutidas e de símbolos ficam como estão.
     */
    private function withFormEncoding(string $inputFile, string $workspace): string
    {
        [$objects] = PdfPages::read($this->process, $inputFile, $workspace . '/formulario.json');

        $rootRef = $objects->trailer()->{'/Root'};
        $form    = $objects->dictionaryCopy($objects->resolve($rootRef)->{'/AcroForm'} ?? null);
        $dr      = $objects->dictionaryCopy($form->{'/DR'} ?? null);
        $fonts   = $objects->dictionaryCopy($dr->{'/Font'} ?? null);
        $changed = false;

        foreach ((array) $fonts as $key => $value) {
            $font = $objects->dictionaryCopy($value);

            if (
                !in_array($font->{'/Subtype'} ?? null, ['/Type1', '/TrueType'], true)
                || property_exists($font, '/Encoding')
                || in_array($font->{'/BaseFont'} ?? null, ['/Symbol', '/ZapfDingbats'], true)
                || array_intersect(['/FontFile', '/FontFile2', '/FontFile3'], array_keys((array) $objects->resolve($font->{'/FontDescriptor'} ?? null))) !== []
            ) {
                continue;
            }

            $font->{'/Encoding'} = '/WinAnsiEncoding';
            $fonts->{$key}       = $objects->add($font);
            $changed             = true;
        }

        if (!$changed) {
            return $inputFile;
        }

        $dr->{'/Font'}  = $fonts;
        $form->{'/DR'}  = $dr;
        $objects->resolve($rootRef)->{'/AcroForm'} = $form;
        $objects->touch($rootRef);

        $outputFile = $workspace . '/formulario.pdf';
        PdfPages::write($this->process, $objects, $inputFile, $outputFile);

        return $outputFile;
    }

    /**
     * Reduz o conteúdo da página para a esquerda e escreve o texto (uma ou duas linhas) na margem que sobra.
     *
     * @param list<string> $lines já em WinAnsi
     */
    private function stamp(PdfObjects $objects, array $page, array $lines, string $fontRef): void
    {
        $box    = $page['cropBox'] ?? $page['mediaBox'];
        $rotate = (($page['rotate'] % 360) + 360) % 360;
        [$x0, $y0, $x1, $y1] = $box;
        [$width, $height]    = PdfPages::visibleSize($page);

        // Coordenadas "de leitura" (origem embaixo à esquerda de quem lê) para as da página, e a volta.
        [$toPage, $toReading] = match ($rotate) {
            90      => [[0, 1, -1, 0, $x1, $y0], [0, -1, 1, 0, -$y0, $x1]],
            180     => [[-1, 0, 0, -1, $x1, $y1], [-1, 0, 0, -1, $x1, $y1]],
            270     => [[0, -1, 1, 0, $x0, $y1], [0, 1, -1, 0, $y1, -$x0]],
            default => [[1, 0, 0, 1, $x0, $y0], [1, 0, 0, 1, -$x0, -$y0]],
        };
        $scale  = ($width - self::MARGIN) / $width;
        $shrink = [$scale, 0, 0, $scale, 0, $height * (1 - $scale) / 2];
        $n      = static fn (float $v): string => PdfSyntax::number($v);
        $cm     = static fn (array $m): string => PdfSyntax::matrix($m) . " cm\n";

        $before = "q\n" . $cm($toPage) . $cm($shrink) . $cm($toReading)
            . $n($x0) . ' ' . $n($y0) . ' ' . $n($x1 - $x0) . ' ' . $n($y1 - $y0) . " re W n\n";

        $size    = count($lines) > 1 ? 7.0 : 8.0;
        $longest = static fn (float $size): float => max(array_map(static fn (string $text): float => PdfHelvetica::width($text, $size), $lines));

        while ($size > 4 && $longest($size) > $height - 40) {
            $size -= 0.5;
        }

        $line    = $width - self::MARGIN + 4;
        $written = '';

        // Deitado, "para baixo" na leitura do texto é para a direita na folha.
        foreach ($lines as $index => $text) {
            $baseX    = count($lines) > 1 ? $width - 15 + 9 * $index : $width - 11;
            $startY   = max(20.0, ($height - PdfHelvetica::width($text, $size)) / 2);
            $written .= '0 1 -1 0 ' . $n($baseX) . ' ' . $n($startY) . ' Tm ' . PdfHelvetica::literal($text) . " Tj\n";
        }

        $after = "\nQ\nq\n" . $cm($toPage)
            . '0 G 0.5 w ' . $n($line) . ' 20 m ' . $n($line) . ' ' . $n($height - 20) . " l S\n"
            . "0 g\nBT " . self::FONT . ' ' . $n($size) . " Tf\n" . $written . "ET\nQ\n";

        $dict = $objects->resolve($page['ref']);
        $objects->wrapContent($dict, $before, $after);

        $resources = $objects->dictionaryCopy($page['resources']);
        $fonts     = $objects->dictionaryCopy($resources->{'/Font'} ?? null);

        $fonts->{self::FONT}  = $fontRef;
        $resources->{'/Font'} = $fonts;
        $dict->{'/Resources'} = $resources;
        unset($dict->{'/Annots'});
        $objects->touch($page['ref']);
    }

    /**
     * Marca à esquerda do carimbo: ICP-Brasil e a certificadora. Só diz ICP-Brasil quando o
     * certificado é dela. O tipo (A1, A3) não entra: não muda o valor da assinatura.
     *
     * @param string $about a linha do certificado (certificateLine()), ou vazio
     * @return list<string>
     */
    private static function boxMark(string $about): array
    {
        if (!str_contains($about, '(ICP-Brasil)')) {
            return ['Assinatura', 'digital'];
        }

        return preg_match('/, emitido por (.+?), válido até /u', $about, $match) === 1 ? ['ICP-Brasil', $match[1]] : ['ICP-Brasil'];
    }

    /** @return list<string> as linhas à direita, como no selo do gov.br */
    private static function boxLines(string $name, DateTimeImmutable $now): array
    {
        return [
            'Documento assinado digitalmente',
            mb_strtoupper(self::line($name)),
            'Data: ' . $now->format('d/m/Y H:i:sO'),
            'Verifique em https://validar.iti.gov.br',
        ];
    }

    /**
     * Campo de assinatura com o espaço reservado: invisível, ou com a aparência e o retângulo dados.
     */
    private function addSignatureField(PdfObjects $objects, string $pageRef, string $name, DateTimeImmutable $now, ?string $form = null, array $rect = [0, 0, 0, 0]): void
    {
        $signature = $objects->add((object) [
            '/Type'      => '/Sig',
            '/Filter'    => '/Adobe.PPKLite',
            '/SubFilter' => '/ETSI.CAdES.detached',
            '/ByteRange' => [0, 1000000000, 1000000000, 1000000000],
            '/Contents'  => 'b:' . str_repeat('00', self::RESERVED),
            '/M'         => 'u:D:' . $now->format('YmdHis') . str_replace(':', "'", $now->format('P')) . "'",
            '/Name'      => 'u:' . $name,
        ]);
        $widget = $objects->add((object) ([
            '/Type'    => '/Annot',
            '/Subtype' => '/Widget',
            '/FT'      => '/Sig',
            '/T'       => 'u:Assinatura' . $now->format('YmdHis'),
            '/F'       => 132,
            '/Rect'    => $rect,
            '/P'       => $pageRef,
            '/V'       => $signature,
        ] + ($form === null ? [] : ['/AP' => (object) ['/N' => $form]])));

        $page = $objects->resolve($pageRef);
        $annots = $objects->resolve($page->{'/Annots'} ?? null);
        $page->{'/Annots'} = [...(is_array($annots) ? $annots : []), $widget];
        $objects->touch($pageRef);

        $rootRef = $objects->trailer()->{'/Root'};
        $root    = $objects->resolve($rootRef);
        $root->{'/AcroForm'} = (object) ['/Fields' => [$widget], '/SigFlags' => 3];
        $objects->touch($rootRef);
    }

    /** Posição do "<" do espaço reservado (só zeros), ou null. */
    private static function placeholder(string $pdf): ?int
    {
        $start = strpos($pdf, '<' . str_repeat('0', 2 * self::RESERVED) . '>');

        return $start === false ? null : $start;
    }

    /** Escreve o intervalo assinado: o arquivo inteiro menos o espaço da assinatura. */
    private function writeByteRange(string $file): void
    {
        $pdf     = (string) file_get_contents($file);
        $start   = self::placeholder($pdf);
        $pattern = '/\/ByteRange\s*\[\s*0\s+1000000000\s+1000000000\s+1000000000\s*\]/';

        if ($start === null || !preg_match($pattern, $pdf, $match, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Não encontrei o espaço da assinatura no PDF preparado.');
        }

        $end   = $start + 2 * self::RESERVED + 2;
        $range = sprintf('/ByteRange [0 %d %d %d', $start, $end, strlen($pdf) - $end);
        $range = str_pad($range, strlen($match[0][0]) - 1) . ']';

        file_put_contents($file, substr_replace($pdf, $range, $match[0][1], strlen($match[0][0])));
    }

    /** Linha sobre o certificado de quem vai assinar, recebido em base64 (DER). */
    private static function certificateLine(string $certificate): string
    {
        $pem = "-----BEGIN CERTIFICATE-----\n"
            . chunk_split(preg_replace('/\s+/', '', $certificate) ?? '', 64, "\n")
            . "-----END CERTIFICATE-----\n";
        $description = PdfCertificate::describe($pem);

        if ($description === '') {
            throw new PdfToolException('invalid_request', 'O certificado enviado não é válido.');
        }

        return self::line(mb_strtoupper(mb_substr($description, 0, 1)) . mb_substr($description, 1));
    }

    /** Texto numa linha só, sem controles, com até 200 caracteres. */
    private static function line(string $text): string
    {
        return trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '', 0, 200));
    }
}

<?php

declare(strict_types=1);

/**
 * Desenha nas páginas o que substitui as assinaturas: o carimbo original
 * e o aviso (na faixa da borda inferior ou, sem carimbo, no local).
 */
final class PdfSignatureStamp
{
    private const FONT = '/PdfToolsAviso';
    private const STAMP = '/PdfToolsCarimbo';

    // Faixa na borda da página.
    private const MARGIN_FONT_SIZE = 7.0;
    private const MARGIN_LINE_HEIGHT = 8.5;
    private const MARGIN_PADDING_Y = 4.0;
    private const MARGIN_PADDING_X = 12.0;

    // Aviso no local da assinatura visível sem carimbo: tenta do maior ao menor tamanho.
    private const BOX_MAX_FONT_SIZE = 9.0;
    private const BOX_MIN_FONT_SIZE = 4.0;
    private const BOX_PADDING = 3.0;

    /**
     * @param string $text texto do chamador para a faixa (vazio = aviso padrão)
     * @param bool   $forA4 a página ainda será reduzida para A4 (PdfA4)
     */
    public function draw(PdfObjects $objects, array $pages, array $widgets, array $signatures, string $text, bool $forA4 = false): void
    {
        $fontRef = $objects->add((object) [
            '/Type'     => '/Font',
            '/Subtype'  => '/Type1',
            '/BaseFont' => '/Helvetica',
            '/Encoding' => '/WinAnsiEncoding',
        ]);

        // Texto do chamador (campo notice[] da API): vai na faixa no lugar do aviso padrão.
        $marginText = $text !== '' ? $text : self::marginText(array_values($signatures));

        foreach ($pages as $pageIndex => $page) {
            $operators = '';
            $covered   = [];
            $stamps    = [];

            foreach ($widgets as $widget) {
                if ($widget['page'] !== $pageIndex || !$widget['visible']) {
                    continue;
                }

                // Carimbo original mantido no conteúdo da página.
                if ($widget['appearance'] !== null) {
                    $name           = self::STAMP . count($stamps);
                    $stamps[$name]  = $widget['appearance']['ref'];
                    $operators     .= self::stamp($widget['rect'], $widget['appearance'], $name);
                    continue;
                }

                // Sem aparência: aviso no local da assinatura.
                if ($text !== '') {
                    continue;
                }

                $box = $this->boxNotice(
                    $widget['rect'],
                    $page['rotate'],
                    self::boxText($signatures[$widget['signature']])
                );

                if ($box !== null) {
                    $operators .= $box;
                    $covered[$widget['signature']] = true;
                }
            }

            $pageDict = $objects->resolve($page['ref']);

            // Faixa na borda, salvo se os avisos acima já citam todas as
            // assinaturas do documento.
            if (count($covered) < count($signatures)) {
                $operators .= $this->marginNotice($pageDict, $page, $marginText, $forA4);
            }

            $this->appendContent($objects, $page, $pageDict, $operators, $fontRef, $stamps);
            $objects->touch($page['ref']);
        }
    }

    /**
     * "Assinado digitalmente no original em 12/03/2026 por Fulano de Tal
     * (CPF 123.456.789-01)."
     *
     * @param array{name: string, document: string, date: string} $signature
     */
    private static function boxText(array $signature): string
    {
        $description = self::describe($signature);

        return 'Assinado digitalmente no original' . ($description === '' ? '' : ' ' . $description) . '.';
    }

    /**
     * Uma assinatura: o mesmo texto da caixa. Várias:
     * "Assinado digitalmente no original: em 12/03/2026 por A (CPF ...); em 13/03/2026 por B."
     *
     * @param list<array{name: string, document: string, date: string}> $signatures
     */
    private static function marginText(array $signatures): string
    {
        if (count($signatures) === 1) {
            return self::boxText($signatures[0]);
        }

        $items = array_map(
            static fn (array $signature): string => self::describe($signature) ?: 'assinatura sem identificação',
            $signatures
        );

        return 'Assinado digitalmente no original: ' . implode('; ', $items) . '.';
    }

    /**
     * "em 12/03/2026 por Fulano de Tal (CPF 123.456.789-01)"; partes
     * ausentes são omitidas.
     *
     * @param array{name: string, document: string, date: string} $signature
     */
    private static function describe(array $signature): string
    {
        $holder = match (true) {
            $signature['name'] !== '' && $signature['document'] !== '' => "{$signature['name']} ({$signature['document']})",
            default                                                    => $signature['name'] . $signature['document'],
        };

        return trim(
            ($signature['date'] !== '' ? 'em ' . $signature['date'] : '')
            . ($holder !== '' ? ' por ' . $holder : '')
        );
    }

    /**
     * Desenha a aparência do widget no retângulo dele, como o leitor
     * faria (PDF 32000, 12.5.5): a /BBox transformada pela /Matrix do
     * form é ajustada ao /Rect.
     *
     * @param array{ref: string, bbox: array, matrix: array} $appearance
     */
    private static function stamp(array $rect, array $appearance, string $name): string
    {
        [$a, $b, $c, $d, $e, $f] = $appearance['matrix'];
        [$x0, $y0, $x1, $y1]     = $appearance['bbox'];

        $xs = [];
        $ys = [];

        foreach ([[$x0, $y0], [$x1, $y0], [$x0, $y1], [$x1, $y1]] as [$x, $y]) {
            $xs[] = $a * $x + $c * $y + $e;
            $ys[] = $b * $x + $d * $y + $f;
        }

        $width  = max($xs) - min($xs);
        $height = max($ys) - min($ys);

        if ($width <= 0 || $height <= 0) {
            return '';
        }

        $scaleX = ($rect[2] - $rect[0]) / $width;
        $scaleY = ($rect[3] - $rect[1]) / $height;

        return 'q ' . PdfSyntax::matrix([
            $scaleX, 0, 0, $scaleY,
            $rect[0] - min($xs) * $scaleX,
            $rect[1] - min($ys) * $scaleY,
        ]) . ' cm ' . $name . " Do Q\n";
    }

    /**
     * Aviso dentro do retângulo da assinatura. Null se o texto não couber
     * nem no menor tamanho de fonte.
     */
    private function boxNotice(array $rect, int $rotate, string $text): ?string
    {
        [$matrix, $width, $height] = self::orient($rect, $rotate);

        $encoded = PdfHelvetica::encode($text);
        $inner   = $width - 2 * self::BOX_PADDING;
        $words   = explode(' ', $encoded);

        for ($size = self::BOX_MAX_FONT_SIZE; $size >= self::BOX_MIN_FONT_SIZE; $size -= 0.5) {
            // Nenhuma palavra (ex.: "CPF 123.456.789-01", unido por espaço
            // inseparável) pode ser cortada: diminui a fonte.
            foreach ($words as $word) {
                if (PdfHelvetica::width($word, $size) > $inner) {
                    continue 2;
                }
            }

            $lineHeight = $size * 1.2;
            $lines      = PdfHelvetica::wrap($encoded, $size, $inner);
            $textHeight = $size * 0.93 + (count($lines) - 1) * $lineHeight;

            if ($inner <= 0 || $textHeight > $height - 2 * self::BOX_PADDING) {
                continue;
            }

            // Bloco centralizado na caixa.
            $top = ($height + $textHeight) / 2 - $size * 0.72;

            return 'q ' . PdfSyntax::matrix($matrix) . " cm\n"
                . '1 g 0 0 ' . PdfSyntax::number($width) . ' ' . PdfSyntax::number($height) . " re f\n"
                . '0.35 G 0.8 w 0.4 0.4 ' . PdfSyntax::number($width - 0.8) . ' ' . PdfSyntax::number($height - 0.8) . " re S\n"
                . self::textLines($lines, $size, $lineHeight, $width, $top)
                . "Q\n";
        }

        return null;
    }

    /**
     * Acrescenta uma faixa à borda inferior (na orientação de leitura) da
     * página e desenha o aviso nela. Aumenta /MediaBox e /CropBox.
     */
    private function marginNotice(stdClass $pageDict, array $page, string $text, bool $forA4): string
    {
        $visible = $page['cropBox'] ?? $page['mediaBox'];
        $rotate  = $page['rotate'];

        [$readingWidth, $readingHeight] = PdfPages::visibleSize($page);

        // Medidas da faixa ampliadas na proporção em que a página vai encolher.
        $zoom       = $forA4 ? 1 / PdfA4::scale($readingWidth, $readingHeight) : 1.0;
        $fontSize   = self::MARGIN_FONT_SIZE * $zoom;
        $lineHeight = self::MARGIN_LINE_HEIGHT * $zoom;
        $paddingY   = self::MARGIN_PADDING_Y * $zoom;

        $encoded = PdfHelvetica::encode($text);
        $lines   = PdfHelvetica::wrap(
            $encoded,
            $fontSize,
            max(10.0, $readingWidth - 2 * self::MARGIN_PADDING_X * $zoom)
        );

        $height = 2 * $paddingY + $fontSize * 0.93 + (count($lines) - 1) * $lineHeight;

        // Faixa fora da área atual, no lado que fica embaixo na leitura.
        [$x0, $y0, $x1, $y1] = $visible;

        [$strip, $grow] = match ($rotate) {
            90      => [[$x1, $y0, $x1 + $height, $y1], [2, $height]],
            180     => [[$x0, $y1, $x1, $y1 + $height], [3, $height]],
            270     => [[$x0 - $height, $y0, $x0, $y1], [0, -$height]],
            default => [[$x0, $y0 - $height, $x1, $y0], [1, -$height]],
        };

        [$side, $delta] = $grow;

        foreach (['/MediaBox' => $page['mediaBox'], '/CropBox' => $page['cropBox']] as $key => $box) {
            if ($box === null) {
                continue;
            }

            // A faixa parte da borda visível; a MediaBox cresce até ela.
            $box[$side] = $delta < 0
                ? min($box[$side], $visible[$side] + $delta)
                : max($box[$side], $visible[$side] + $delta);

            $pageDict->{$key} = $box;
        }

        [$matrix, $width, $stripHeight] = self::orient($strip, $rotate);

        $top = $stripHeight - $paddingY - $fontSize * 0.72;

        return 'q ' . PdfSyntax::matrix($matrix) . " cm\n"
            . '1 g 0 0 ' . PdfSyntax::number($width) . ' ' . PdfSyntax::number($stripHeight) . " re f\n"
            . '0.55 G 0.6 w 0 ' . PdfSyntax::number($stripHeight) . ' m ' . PdfSyntax::number($width) . ' '
            . PdfSyntax::number($stripHeight) . " l S\n"
            . self::textLines($lines, $fontSize, $lineHeight, $width, $top)
            . "Q\n";
    }

    /** Linhas centralizadas, de cima para baixo, a partir da linha de base $top. */
    private static function textLines(array $lines, float $size, float $lineHeight, float $width, float $top): string
    {
        $operators = "0.15 g\nBT " . self::FONT . ' ' . PdfSyntax::number($size) . " Tf\n";

        foreach ($lines as $index => $line) {
            $x = max(0.0, ($width - PdfHelvetica::width($line, $size)) / 2);
            $y = $top - $index * $lineHeight;

            $operators .= '1 0 0 1 ' . PdfSyntax::number($x) . ' ' . PdfSyntax::number($y) . ' Tm '
                . PdfHelvetica::literal($line) . " Tj\n";
        }

        return $operators . "ET\n";
    }

    /**
     * Sistema de coordenadas "de leitura" de um retângulo da página:
     * origem no canto inferior esquerdo como o leitor vê a página
     * (considerando /Rotate), eixo x para a direita.
     *
     * @return array{0: array, 1: float, 2: float} [matriz, largura, altura]
     */
    private static function orient(array $box, int $rotate): array
    {
        [$x0, $y0, $x1, $y1] = $box;
        $w = $x1 - $x0;
        $h = $y1 - $y0;

        return match ($rotate) {
            90      => [[0, 1, -1, 0, $x1, $y0], $h, $w],
            180     => [[-1, 0, 0, -1, $x1, $y1], $w, $h],
            270     => [[0, -1, 1, 0, $x0, $y1], $h, $w],
            default => [[1, 0, 0, 1, $x0, $y0], $w, $h],
        };
    }

    /**
     * Envolve o conteúdo original em q/Q (estado gráfico isolado) e
     * acrescenta carimbos e aviso, com fonte e carimbos nos recursos da
     * página.
     *
     * @param array<string, string> $stamps nome => form XObject do carimbo
     */
    private function appendContent(PdfObjects $objects, array $page, stdClass $pageDict, string $operators, string $fontRef, array $stamps): void
    {
        if ($operators === '') {
            return;
        }

        $contents = $objects->resolve($pageDict->{'/Contents'} ?? null);
        $original = $pageDict->{'/Contents'} ?? null;

        // /Contents: stream único, array de streams ou referência a array.
        $streams = match (true) {
            is_array($contents)              => $contents,
            PdfObjects::isRef($original)     => [$original],
            default                          => [],
        };

        $pageDict->{'/Contents'} = [
            $objects->addStream("q\n"),
            ...$streams,
            $objects->addStream("Q\n" . $operators),
        ];

        // Recursos: cópia própria da página, sem mexer em dicionários
        // compartilhados com outras páginas.
        $resources = $objects->dictionaryCopy($page['resources']);

        $fonts = $objects->dictionaryCopy($resources->{'/Font'} ?? null);

        $fonts->{self::FONT}       = $fontRef;
        $resources->{'/Font'}      = $fonts;

        if ($stamps !== []) {
            $xobjects = $objects->dictionaryCopy($resources->{'/XObject'} ?? null);

            foreach ($stamps as $name => $ref) {
                $xobjects->{$name} = $ref;
            }

            $resources->{'/XObject'} = $xobjects;
        }

        $pageDict->{'/Resources'}  = $resources;
    }
}

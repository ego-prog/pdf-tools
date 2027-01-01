<?php

declare(strict_types=1);

/**
 * Carimbo retangular da assinatura nova, no lugar que o usuário escolheu: o desenho é a
 * aparência do próprio campo de assinatura, e a página não é reduzida. Segue o selo do
 * gov.br (marca à esquerda, quatro linhas à direita, sem moldura nem fundo), com a marca
 * da ICP-Brasil e a certificadora no lugar do logotipo.
 */
final class PdfSignBox
{
    /** Tamanho do carimbo em pontos (cerca de 7 × 1,6 cm). As telas usam os mesmos valores. */
    public const WIDTH  = 200.0;
    public const HEIGHT = 44.0;

    /** Largura reservada à marca, à esquerda. */
    private const MARK = 60.0;

    /** A Helvetica em negrito é um pouco mais larga que a normal, de quem temos as medidas. */
    private const BOLD = 1.1;

    /**
     * Cria a aparência e diz onde ela fica na página.
     *
     * $x e $y são o canto superior esquerdo do carimbo, em fração (0 a 1) da largura e
     * da altura da página como ela é vista. O carimbo é puxado para dentro da página.
     *
     * @param list<string> $mark marca à esquerda (ex.: ["ICP-Brasil", "AC OAB G3"])
     * @param list<string> $lines título, nome, data e onde verificar
     * @return array{0: string, 1: array} [referência do form XObject, /Rect]
     */
    public static function create(PdfObjects $objects, array $page, string $fontRef, array $mark, array $lines, float $x, float $y): array
    {
        [$x0, $y0, $x1, $y1] = $page['cropBox'] ?? $page['mediaBox'];
        [$width, $height]    = PdfPages::visibleSize($page);
        $rotate              = (($page['rotate'] % 360) + 360) % 360;

        $boxWidth  = min(self::WIDTH, $width);
        $boxHeight = min(self::HEIGHT * $boxWidth / self::WIDTH, $height);
        $left      = max(0.0, min($x * $width, $width - $boxWidth));
        $bottom    = max(0.0, min($height - $y * $height - $boxHeight, $height - $boxHeight));

        // Das coordenadas de quem lê (origem embaixo à esquerda) para as da página.
        [$a, $b, $c, $d, $e, $f] = match ($rotate) {
            90      => [0, 1, -1, 0, $x1, $y0],
            180     => [-1, 0, 0, -1, $x1, $y1],
            270     => [0, -1, 1, 0, $x0, $y1],
            default => [1, 0, 0, 1, $x0, $y0],
        };
        $xs = [];
        $ys = [];

        foreach ([[$left, $bottom], [$left + $boxWidth, $bottom + $boxHeight]] as [$px, $py]) {
            $xs[] = $a * $px + $c * $py + $e;
            $ys[] = $b * $px + $d * $py + $f;
        }

        $bold = $objects->add((object) [
            '/Type'     => '/Font',
            '/Subtype'  => '/Type1',
            '/BaseFont' => '/Helvetica-Bold',
            '/Encoding' => '/WinAnsiEncoding',
        ]);
        $form = $objects->addStream(self::draw($mark, $lines), (object) [
            '/Type'      => '/XObject',
            '/Subtype'   => '/Form',
            '/BBox'      => [0, 0, self::WIDTH, self::HEIGHT],
            '/Matrix'    => [$a, $b, $c, $d, 0, 0],
            '/Resources' => (object) ['/Font' => (object) ['/F0' => $fontRef, '/F1' => $bold]],
        ]);

        return [$form, [min($xs), min($ys), max($xs), max($ys)]];
    }

    /**
     * @param list<string> $mark
     * @param list<string> $lines
     */
    private static function draw(array $mark, array $lines): string
    {
        $n = static fn (float $v): string => PdfSyntax::number($v);

        // Escreve a partir de $x, ou centrado em torno dele, diminuindo até caber em $room.
        $write = static function (string $font, string $line, float $size, float $x, float $y, float $room, bool $center = false) use ($n): string {
            $encoded = PdfHelvetica::encode($line);
            $factor  = $font === '/F1' ? self::BOLD : 1.0;

            while ($size > 3 && PdfHelvetica::width($encoded, $size) * $factor > $room) {
                $size -= 0.25;
            }

            if ($center) {
                $x -= PdfHelvetica::width($encoded, $size) * $factor / 2;
            }

            return 'BT ' . $font . ' ' . $n($size) . ' Tf ' . $n($x) . ' ' . $n($y) . ' Td ' . PdfHelvetica::literal($encoded) . " Tj ET\n";
        };

        $text = "0 g\n";

        // Marca: a primeira linha em destaque; o que vier depois (a certificadora), pequeno e
        // em até duas linhas, para um nome comprido não ficar ilegível.
        $top    = array_shift($mark);
        $detail = [];

        foreach ($mark as $line) {
            array_push($detail, ...self::wrap($line, 7.0, self::MARK - 4));
        }

        $y     = $detail === [] ? 19.0 : (count($detail) === 1 ? 24.0 : 27.0);
        $text .= $write('/F1', $top, 11.0, self::MARK / 2, $y, self::MARK - 4, true);

        foreach ($detail as $index => $line) {
            $text .= $write('/F0', $line, 7.0, self::MARK / 2, (count($detail) === 1 ? 12.0 : 16.0) - 8 * $index, self::MARK - 4, true);
        }

        foreach (array_values($lines) as $index => $line) {
            $text .= $write($index === 1 ? '/F1' : '/F0', $line, 7.0, self::MARK + 2, self::HEIGHT - 10 - 10 * $index, self::WIDTH - self::MARK - 4);
        }

        return $text;
    }

    /**
     * Parte em duas, no espaço que deixa as metades mais parecidas, o que não cabe em $room.
     *
     * @return list<string>
     */
    private static function wrap(string $line, float $size, float $room): array
    {
        $width = static fn (string $text): float => PdfHelvetica::width(PdfHelvetica::encode($text), $size);
        $words = explode(' ', $line);

        if ($width($line) <= $room || count($words) < 2) {
            return [$line];
        }

        $best = [$line];

        for ($i = 1; $i < count($words); $i++) {
            $halves = [implode(' ', array_slice($words, 0, $i)), implode(' ', array_slice($words, $i))];

            if (max(array_map($width, $halves)) < max(array_map($width, $best))) {
                $best = $halves;
            }
        }

        return $best;
    }
}

<?php

declare(strict_types=1);

/**
 * Carimbo retangular da assinatura nova, no lugar que o usuário escolheu: o desenho
 * é a aparência do próprio campo de assinatura, e a página não é reduzida.
 */
final class PdfSignBox
{
    /** Tamanho do carimbo em pontos (cerca de 7,4 × 2,1 cm). */
    public const WIDTH  = 210.0;
    public const HEIGHT = 60.0;

    private const PADDING = 6.0;

    /**
     * Cria a aparência e diz onde ela fica na página.
     *
     * $x e $y são o canto superior esquerdo do carimbo, em fração (0 a 1) da largura e
     * da altura da página como ela é vista. O carimbo é puxado para dentro da página.
     *
     * @param list<string> $lines título, nome e demais linhas
     * @return array{0: string, 1: array} [referência do form XObject, /Rect]
     */
    public static function create(PdfObjects $objects, array $page, string $fontRef, array $lines, float $x, float $y): array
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

        $form = $objects->addStream(self::draw($lines), (object) [
            '/Type'      => '/XObject',
            '/Subtype'   => '/Form',
            '/BBox'      => [0, 0, self::WIDTH, self::HEIGHT],
            '/Matrix'    => [$a, $b, $c, $d, 0, 0],
            '/Resources' => (object) ['/Font' => (object) ['/F0' => $fontRef]],
        ]);

        return [$form, [min($xs), min($ys), max($xs), max($ys)]];
    }

    /** @param list<string> $lines */
    private static function draw(array $lines): string
    {
        $n     = static fn (float $v): string => PdfSyntax::number($v);
        $inner = self::WIDTH - 2 * self::PADDING;
        $step  = (self::HEIGHT - 2 * self::PADDING) / max(1, count($lines));
        $text  = '';

        foreach (array_values($lines) as $index => $line) {
            $encoded = PdfHelvetica::encode($line);
            $size    = $index === 1 ? 9.0 : 7.0; // o nome em destaque

            while ($size > 3 && PdfHelvetica::width($encoded, $size) > $inner) {
                $size -= 0.25;
            }

            $baseline = self::HEIGHT - self::PADDING - ($index + 0.5) * $step - $size * 0.35;
            $text    .= 'BT /F0 ' . $n($size) . ' Tf ' . $n(self::PADDING) . ' ' . $n($baseline) . ' Td '
                . PdfHelvetica::literal($encoded) . " Tj ET\n";
        }

        return '1 g 0 0 ' . $n(self::WIDTH) . ' ' . $n(self::HEIGHT) . " re f\n"
            . '0.25 G 0.8 w 0.4 0.4 ' . $n(self::WIDTH - 0.8) . ' ' . $n(self::HEIGHT - 0.8) . " re S\n"
            . "0 g\n" . $text;
    }
}

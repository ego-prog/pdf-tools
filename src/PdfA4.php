<?php

declare(strict_types=1);

/**
 * Padroniza as páginas em A4, em pé ou deitada conforme cada uma.
 *
 * Página maior é reduzida para caber; menor fica no tamanho original,
 * centralizada na folha. Muda só a folha e a escala do que está nela: texto
 * e imagens continuam direto na página (e não num form XObject), para os
 * leitores que reconhecem o texto de imagens continuarem a fazê-lo.
 */
final class PdfA4
{
    public const SHORT = 595.28;
    public const LONG = 841.89;

    // Folga para os arredondamentos de quem gerou o PDF.
    private const TOLERANCE = 2.0;

    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /** Quanto uma página deste tamanho é reduzida para caber na folha (1 = nada). */
    public static function scale(float $width, float $height): float
    {
        return min(1.0, self::SHORT / max(1.0, min($width, $height)), self::LONG / max(1.0, max($width, $height)));
    }

    /**
     * @return bool false = todas as páginas já eram A4; nada é gravado.
     */
    public function fit(string $inputFile, string $outputFile): bool
    {
        [$objects, $pages] = PdfPages::read($this->process, $inputFile, $outputFile . '.json');

        $done    = [];
        $changed = false;

        foreach ($pages as $page) {
            [$width, $height] = PdfPages::visibleSize($page);
            $sheet = $width > $height ? [self::LONG, self::SHORT] : [self::SHORT, self::LONG];

            if (abs($width - $sheet[0]) <= self::TOLERANCE && abs($height - $sheet[1]) <= self::TOLERANCE) {
                continue;
            }

            // A folha nas coordenadas da página, antes do /Rotate.
            if ($page['rotate'] % 180 !== 0) {
                $sheet = array_reverse($sheet);
            }

            self::place($objects, $page, $sheet, self::scale($width, $height), $done);
            $changed = true;
        }

        if (!$changed) {
            return false;
        }

        PdfPages::write($this->process, $objects, $inputFile, $outputFile);
        PdfFile::assertCreated($outputFile, 'O PDF em A4 não foi criado.');

        return true;
    }

    /**
     * Troca a folha da página e leva a parte visível, na escala dada, para o
     * centro dela, com as anotações junto.
     *
     * @param array{0: float, 1: float} $sheet
     * @param array<string, true>       $done  anotações já movidas
     */
    private static function place(PdfObjects $objects, array $page, array $sheet, float $scale, array &$done): void
    {
        [$x0, $y0, $x1, $y1] = $page['cropBox'] ?? $page['mediaBox'];

        $move = [
            ($sheet[0] - $scale * ($x1 - $x0)) / 2 - $scale * $x0,
            ($sheet[1] - $scale * ($y1 - $y0)) / 2 - $scale * $y0,
        ];

        $pageDict = $objects->resolve($page['ref']);

        $pageDict->{'/MediaBox'} = [0, 0, ...$sheet];
        $pageDict->{'/CropBox'}  = [0, 0, ...$sheet];
        unset($pageDict->{'/TrimBox'}, $pageDict->{'/BleedBox'}, $pageDict->{'/ArtBox'});

        // O recorte mantém fora o que já não aparecia.
        $objects->wrapContent(
            $pageDict,
            'q ' . PdfSyntax::matrix([$scale, 0, 0, $scale, ...$move], 5) . ' cm '
                . PdfSyntax::matrix([$x0, $y0, $x1 - $x0, $y1 - $y0]) . " re W n\n",
            "\nQ\n"
        );

        $annotations = $objects->resolve($pageDict->{'/Annots'} ?? null);

        if (is_array($annotations)) {
            $moved = [];

            foreach ($annotations as $entry) {
                $annotation = $objects->resolve($entry);

                if ($annotation instanceof stdClass && !isset($done[is_string($entry) ? $entry : ''])) {
                    self::moveAnnotation($objects, $annotation, $scale, $move);

                    if (PdfObjects::isRef($entry)) {
                        $objects->set($entry, $annotation);
                        $done[$entry] = true;
                    }
                }

                $moved[] = PdfObjects::isRef($entry) ? $entry : $annotation;
            }

            $pageDict->{'/Annots'} = $moved;
        }

        self::movePatterns($objects, $page, $pageDict, $scale, $move, $done);
        $objects->touch($page['ref']);
    }

    /**
     * Os padrões de preenchimento (fundos repetidos, degradês) se orientam
     * pela folha, e não pelo conteúdo: recebem a mesma escala e posição.
     */
    private static function movePatterns(PdfObjects $objects, array $page, stdClass $pageDict, float $scale, array $move, array &$done): void
    {
        $resources = $objects->dictionaryCopy($page['resources']);
        $patterns  = $objects->dictionaryCopy($resources->{'/Pattern'} ?? null);

        if ((array) $patterns === []) {
            return;
        }

        $moved = static function (stdClass $pattern) use ($objects, $scale, $move): stdClass {
            [$a, $b, $c, $d, $e, $f] = $objects->resolve($pattern->{'/Matrix'} ?? null) ?? [1, 0, 0, 1, 0, 0];

            $pattern->{'/Matrix'} = array_map(
                static fn (float|int $value): float => round($value, 5),
                [$a * $scale, $b * $scale, $c * $scale, $d * $scale, $e * $scale + $move[0], $f * $scale + $move[1]]
            );

            return $pattern;
        };

        foreach ((array) $patterns as $name => $entry) {
            $pattern = $objects->resolve($entry);

            if (!$pattern instanceof stdClass) {
                continue;
            }

            if (PdfObjects::isRef($entry) && $objects->isStream($entry)) {
                // Stream não dá para copiar aqui: muda o próprio, uma vez só.
                if (!isset($done[$entry])) {
                    $objects->setStreamDictionary($entry, $moved(PdfObjects::copy($pattern)));
                    $done[$entry] = true;
                }
            } else {
                $patterns->{$name} = $moved(PdfObjects::copy($pattern));
            }
        }

        $resources->{'/Pattern'}  = $patterns;
        $pageDict->{'/Resources'} = $resources;
    }

    /** Coordenadas da anotação: listas de pares x, y. */
    private static function moveAnnotation(PdfObjects $objects, stdClass $annotation, float $scale, array $move): void
    {
        $points = static function (mixed $list) use ($objects, $scale, $move): mixed {
            $list = $objects->resolve($list);

            if (!is_array($list)) {
                return $list;
            }

            return array_map(
                static fn (mixed $value, int $i): mixed => is_numeric($value) ? round($value * $scale + $move[$i % 2], 3) : $value,
                $list,
                array_keys($list)
            );
        };

        foreach (['/Rect', '/QuadPoints', '/L', '/Vertices', '/CL'] as $key) {
            if (isset($annotation->{$key})) {
                $annotation->{$key} = $points($annotation->{$key});
            }
        }

        if (isset($annotation->{'/InkList'})) {
            $annotation->{'/InkList'} = array_map($points, (array) $objects->resolve($annotation->{'/InkList'}));
        }
    }
}

<?php

declare(strict_types=1);

/**
 * Estrutura de um PDF: os objetos e as páginas com os atributos herdados
 * já resolvidos.
 */
final class PdfPages
{
    /**
     * @param string $jsonFile caminho livre no workspace para o JSON do qpdf
     * @return array{0: PdfObjects, 1: list<array{ref: string, mediaBox: array, cropBox: ?array, rotate: int, resources: mixed}>}
     */
    public static function read(PdfProcess $process, string $inputFile, string $jsonFile, string $password = ''): array
    {
        try {
            $process->runQpdf(
                [...PdfProcess::inputArguments($inputFile, $password), '--json-output', '--json-stream-data=none', $jsonFile],
                dirname($jsonFile),
                allowWarnings: true
            );

            $objects = new PdfObjects((string) file_get_contents($jsonFile));
        } finally {
            @unlink($jsonFile);
        }

        return [$objects, self::pages($objects)];
    }

    /** Grava a cópia do PDF com os objetos alterados; sai sem criptografia. */
    public static function write(PdfProcess $process, PdfObjects $objects, string $inputFile, string $outputFile, string $password = ''): void
    {
        $updateFile = $outputFile . '.update.json';

        try {
            file_put_contents($updateFile, $objects->updateJson());

            $process->runQpdf(
                [...PdfProcess::inputArguments($inputFile, $password), '--decrypt', '--update-from-json=' . $updateFile, $outputFile],
                dirname($outputFile),
                allowWarnings: true
            );
        } finally {
            @unlink($updateFile);
        }
    }

    /** [x0, y0, x1, y1] com os cantos em ordem; null se não for um retângulo. */
    public static function box(mixed $value): ?array
    {
        if (!is_array($value) || count($value) !== 4) {
            return null;
        }

        foreach ($value as $number) {
            if (!is_int($number) && !is_float($number)) {
                return null;
            }
        }

        [$a, $b, $c, $d] = array_map('floatval', $value);

        return [min($a, $c), min($b, $d), max($a, $c), max($b, $d)];
    }

    /**
     * Largura e altura da parte visível, como o leitor vê a página (com
     * /Rotate aplicado).
     *
     * @return array{0: float, 1: float}
     */
    public static function visibleSize(array $page): array
    {
        [$x0, $y0, $x1, $y1] = $page['cropBox'] ?? $page['mediaBox'];
        $size = [$x1 - $x0, $y1 - $y0];

        return $page['rotate'] % 180 === 0 ? $size : array_reverse($size);
    }

    /**
     * Sistema de coordenadas "de leitura" de um retângulo da página: origem no canto inferior
     * esquerdo como o leitor a vê (considerando /Rotate), eixo x para a direita. A matriz
     * leva dessas coordenadas para as da página.
     *
     * @return array{0: array, 1: float, 2: float} [matriz, largura, altura]
     */
    public static function readingFrame(array $box, int $rotate): array
    {
        [$x0, $y0, $x1, $y1] = $box;
        $w = $x1 - $x0;
        $h = $y1 - $y0;

        return match (($rotate % 360 + 360) % 360) {
            90      => [[0, 1, -1, 0, $x1, $y0], $h, $w],
            180     => [[-1, 0, 0, -1, $x1, $y1], $w, $h],
            270     => [[0, -1, 1, 0, $x0, $y1], $h, $w],
            default => [[1, 0, 0, 1, $x0, $y0], $w, $h],
        };
    }

    /** Páginas na ordem do documento. */
    private static function pages(PdfObjects $objects): array
    {
        $root  = $objects->resolve($objects->trailer()->{'/Root'} ?? null);
        $pages = [];

        if (!$root instanceof stdClass) {
            return [];
        }

        $visited = [];
        $walk    = function (mixed $nodeRef, array $inherited, int $depth) use (&$walk, &$pages, &$visited, $objects): void {
            if (!PdfObjects::isRef($nodeRef) || isset($visited[$nodeRef]) || $depth > 64) {
                return;
            }

            $visited[$nodeRef] = true;
            $node = $objects->resolve($nodeRef);

            if (!$node instanceof stdClass) {
                return;
            }

            foreach (['/MediaBox', '/CropBox', '/Rotate', '/Resources'] as $key) {
                if (property_exists($node, $key)) {
                    $inherited[$key] = $node->{$key};
                }
            }

            $kids = $objects->resolve($node->{'/Kids'} ?? null);

            if (is_array($kids) && ($node->{'/Type'} ?? '/Pages') !== '/Page') {
                foreach ($kids as $kid) {
                    $walk($kid, $inherited, $depth + 1);
                }

                return;
            }

            $mediaBox = self::box($objects->resolve($inherited['/MediaBox'] ?? null))
                ?? [0.0, 0.0, 612.0, 792.0];
            $cropBox  = self::box($objects->resolve($inherited['/CropBox'] ?? null));
            $rotate   = $objects->resolve($inherited['/Rotate'] ?? 0);

            $pages[] = [
                'ref'       => $nodeRef,
                'mediaBox'  => $mediaBox,
                'cropBox'   => $cropBox,
                'rotate'    => ((int) (is_numeric($rotate) ? $rotate : 0) % 360 + 360) % 360,
                'resources' => $inherited['/Resources'] ?? null,
            ];
        };

        $walk($root->{'/Pages'} ?? null, [], 0);

        return $pages;
    }
}

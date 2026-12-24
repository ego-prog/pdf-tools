<?php

declare(strict_types=1);

/**
 * Converte uma imagem JPG ou PNG num PDF de uma página A4.
 *
 * - JPG entra como está (DCTDecode), sem recompressão; a orientação
 *   gravada pela câmera (EXIF) é aplicada na página.
 * - PNG entra sem perda: os dados comprimidos do próprio PNG viram o
 *   stream do PDF (FlateDecode com preditor PNG). PNG com transparência
 *   ou entrelaçado é antes regravado pelo GD sobre fundo branco.
 *
 * Com $maxSide, a imagem maior que isso é reduzida (e regravada em JPEG).
 *
 * A página é A4, em pé ou deitada conforme a imagem. A imagem fica
 * centralizada, no tamanho natural (resolução do arquivo, mínimo
 * 150 dpi) e reduzida, se preciso, para caber dentro das margens.
 */
final class PdfImage
{
    private const MARGIN = 28.35;            // 10 mm

    private const MIN_DPI = 150;
    private const MAX_DPI = 1200;

    // Só o caminho que decodifica a imagem (PNG com transparência ou
    // entrelaçado) usa memória proporcional aos pixels.
    private const MAX_DECODED_PIXELS = 40_000_000;
    private const MAX_PIXELS = 200_000_000;

    public static function convert(string $imageFile, string $outputFile, ?int $maxSide = null): void
    {
        $info = @getimagesize($imageFile);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new PdfToolException('invalid_image', 'Não foi possível ler a imagem.', 422);
        }

        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw self::tooLarge();
        }

        $image = match ($info[2]) {
            IMAGETYPE_JPEG => self::jpeg($imageFile, $info),
            IMAGETYPE_PNG  => self::png($imageFile, $outputFile),
            default        => throw new PdfToolException('invalid_image', 'Somente imagens JPG ou PNG são aceitas.', 422),
        };

        if ($maxSide !== null) {
            $image = self::shrink($imageFile, $image, $maxSide);
        }

        self::write($outputFile, $image);
    }

    /**
     * Reduz a imagem ao lado máximo, em JPEG sobre fundo branco; a orientação
     * continua a do original. CMYK e imagem grande demais para decodificar
     * ficam como estão.
     */
    private static function shrink(string $file, array $image, int $maxSide): array
    {
        $ratio = $maxSide / max($image['width'], $image['height']);

        if (
            $ratio >= 1
            || $image['width'] * $image['height'] > self::MAX_DECODED_PIXELS
            || str_contains($image['dict'], '/DeviceCMYK')
        ) {
            return $image;
        }

        $source = @imagecreatefromstring((string) file_get_contents($file));

        if ($source === false) {
            throw new PdfToolException('invalid_image', 'Não foi possível ler a imagem.', 422);
        }

        $width  = max(1, (int) round($image['width'] * $ratio));
        $height = max(1, (int) round($image['height'] * $ratio));
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $image['width'], $image['height']);
        unset($source);

        ob_start();
        imagejpeg($canvas, null, 85);

        return [
            'dict'   => '/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode',
            'data'   => (string) ob_get_clean(),
            'width'  => $width,
            'height' => $height,
            'dpi'    => $image['dpi'] === null ? null : $image['dpi'] * $ratio,
        ] + $image;
    }

    /* ------------------------------------------------------------
     * JPG
     * ---------------------------------------------------------- */

    /** @return array{dict: string, data: string, width: int, height: int, dpi: ?float, orientation: int} */
    private static function jpeg(string $file, array $info): array
    {
        $data = (string) file_get_contents($file);

        $colorSpace = match ($info['channels'] ?? 3) {
            1       => '/DeviceGray',
            4       => '/DeviceCMYK',
            default => '/DeviceRGB',
        };

        // CMYK do Photoshop (marcador Adobe) grava os valores invertidos.
        $decode = $colorSpace === '/DeviceCMYK' && str_contains(substr($data, 0, 65536), "Adobe")
            ? ' /Decode [1 0 1 0 1 0 1 0]'
            : '';

        $exif = function_exists('exif_read_data') ? @exif_read_data($file) : false;
        $exif = is_array($exif) ? $exif : [];

        $orientation = (int) ($exif['Orientation'] ?? 1);

        return [
            'dict'        => "/ColorSpace {$colorSpace} /BitsPerComponent 8 /Filter /DCTDecode{$decode}",
            'data'        => $data,
            'width'       => $info[0],
            'height'      => $info[1],
            'dpi'         => self::jfifDpi($data) ?? self::exifDpi($exif),
            'orientation' => $orientation >= 1 && $orientation <= 8 ? $orientation : 1,
        ];
    }

    /** Densidade do cabeçalho JFIF (APP0), em dpi. */
    private static function jfifDpi(string $data): ?float
    {
        if (substr($data, 6, 5) !== "JFIF\0") {
            return null;
        }

        $units   = ord($data[13]);
        $density = unpack('n', substr($data, 14, 2))[1] ?? 0;

        return match ($units) {
            1       => (float) $density,
            2       => $density * 2.54,
            default => null,
        };
    }

    private static function exifDpi(array $exif): ?float
    {
        $value = $exif['XResolution'] ?? null;

        if (!is_string($value) || !preg_match('#^(\d+)/(\d+)$#', $value, $match) || (int) $match[2] === 0) {
            return null;
        }

        $resolution = (int) $match[1] / (int) $match[2];

        return (int) ($exif['ResolutionUnit'] ?? 2) === 3 ? $resolution * 2.54 : $resolution;
    }

    /* ------------------------------------------------------------
     * PNG
     * ---------------------------------------------------------- */

    /** @return array{dict: string, data: string, width: int, height: int, dpi: ?float, orientation: int} */
    private static function png(string $file, string $outputFile): array
    {
        $png = self::readPng((string) file_get_contents($file));

        if ($png === null) {
            throw self::unreadablePng();
        }

        if ($png['interlace'] !== 0 || in_array($png['colorType'], [4, 6], true) || $png['transparency']) {
            $png = self::flattenPng($file, $outputFile . '.png');
        }

        $colors = match ($png['colorType']) {
            0, 3    => 1,
            default => 3,
        };

        $colorSpace = match ($png['colorType']) {
            0       => '/DeviceGray',
            3       => '[/Indexed /DeviceRGB ' . (intdiv(strlen($png['palette']), 3) - 1) . ' <' . bin2hex($png['palette']) . '>]',
            default => '/DeviceRGB',
        };

        return [
            'dict'        => "/ColorSpace {$colorSpace} /BitsPerComponent {$png['bits']} /Filter /FlateDecode"
                . " /DecodeParms << /Predictor 15 /Colors {$colors} /BitsPerComponent {$png['bits']} /Columns {$png['width']} >>",
            'data'        => $png['data'],
            'width'       => $png['width'],
            'height'      => $png['height'],
            'dpi'         => $png['dpi'],
            'orientation' => 1,
        ];
    }

    /**
     * Regrava o PNG sem transparência (fundo branco) e sem entrelaçamento.
     */
    private static function flattenPng(string $file, string $temporaryFile): array
    {
        [$width, $height] = getimagesize($file) ?: [0, 0];

        if ($width * $height > self::MAX_DECODED_PIXELS) {
            throw self::tooLarge();
        }

        $source = @imagecreatefrompng($file);

        if ($source === false) {
            throw self::unreadablePng();
        }

        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);
        imageinterlace($canvas, false);
        imagesavealpha($canvas, false);

        try {
            imagepng($canvas, $temporaryFile, 6);
            $png = self::readPng((string) file_get_contents($temporaryFile));
        } finally {
            @unlink($temporaryFile);
        }

        if ($png === null) {
            throw new RuntimeException('Falha ao regravar a imagem PNG.');
        }

        return $png;
    }

    /**
     * Blocos do PNG: dimensões, tipo de cor, paleta, transparência,
     * densidade (pHYs) e os dados IDAT concatenados.
     */
    private static function readPng(string $data): ?array
    {
        if (!str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        $png = ['palette' => '', 'transparency' => false, 'dpi' => null, 'data' => ''];
        $offset = 8;

        while ($offset + 8 <= strlen($data)) {
            $length = unpack('N', substr($data, $offset, 4))[1];
            $type   = substr($data, $offset + 4, 4);
            $chunk  = substr($data, $offset + 8, $length);
            $offset += 12 + $length;

            switch ($type) {
                case 'IHDR':
                    $header = unpack('Nwidth/Nheight/Cbits/CcolorType/Ccompression/Cfilter/Cinterlace', $chunk);

                    if ($header === false) {
                        return null;
                    }

                    $png += $header;
                    break;
                case 'PLTE':
                    $png['palette'] = $chunk;
                    break;
                case 'tRNS':
                    $png['transparency'] = true;
                    break;
                case 'pHYs':
                    $phys = unpack('Nx/Ny/Cunit', $chunk);

                    if ($phys !== false && $phys['unit'] === 1) {
                        $png['dpi'] = $phys['x'] * 0.0254;
                    }
                    break;
                case 'IDAT':
                    $png['data'] .= $chunk;
                    break;
                case 'IEND':
                    break 2;
            }
        }

        if (!isset($png['width']) || $png['data'] === '' || ($png['colorType'] === 3 && $png['palette'] === '')) {
            return null;
        }

        return $png;
    }

    /* ------------------------------------------------------------
     * PDF
     * ---------------------------------------------------------- */

    /** @param array{dict: string, data: string, width: int, height: int, dpi: ?float, orientation: int} $image */
    private static function write(string $outputFile, array $image): void
    {
        // Tamanho como a imagem é vista (orientações 5–8 giram 90°).
        $turned = $image['orientation'] >= 5;
        $pixelsWide = $turned ? $image['height'] : $image['width'];
        $pixelsHigh = $turned ? $image['width'] : $image['height'];

        [$pageWidth, $pageHeight] = $pixelsWide > $pixelsHigh
            ? [PdfA4::LONG, PdfA4::SHORT]
            : [PdfA4::SHORT, PdfA4::LONG];

        $dpi = $image['dpi'] !== null && $image['dpi'] >= self::MIN_DPI && $image['dpi'] <= self::MAX_DPI
            ? $image['dpi']
            : self::MIN_DPI;

        $scale = min(
            72 / $dpi,
            ($pageWidth - 2 * self::MARGIN) / $pixelsWide,
            ($pageHeight - 2 * self::MARGIN) / $pixelsHigh
        );

        $w = $pixelsWide * $scale;
        $h = $pixelsHigh * $scale;
        $x = ($pageWidth - $w) / 2;
        $y = ($pageHeight - $h) / 2;

        // Quadrado unitário da imagem → retângulo visível, já girado/espelhado.
        [$a, $b, $c, $d, $e, $f] = match ($image['orientation']) {
            2       => [-$w, 0, 0, $h, $w, 0],
            3       => [-$w, 0, 0, -$h, $w, $h],
            4       => [$w, 0, 0, -$h, 0, $h],
            5       => [0, -$h, -$w, 0, $w, $h],
            6       => [0, -$h, $w, 0, 0, $h],
            7       => [0, $h, $w, 0, 0, 0],
            8       => [0, $h, -$w, 0, $w, 0],
            default => [$w, 0, 0, $h, 0, 0],
        };

        $matrix  = PdfSyntax::matrix([$a, $b, $c, $d, $e + $x, $f + $y], 4);
        $content = "q {$matrix} cm /Im0 Do Q";
        $media   = '[0 0 ' . PdfSyntax::matrix([$pageWidth, $pageHeight], 4) . ']';

        $handle = fopen($outputFile, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Não foi possível criar o PDF da imagem.');
        }

        $offsets = [];
        $object  = static function (int $id, string $body) use ($handle, &$offsets): void {
            $offsets[$id] = ftell($handle);
            fwrite($handle, "{$id} 0 obj\n{$body}\nendobj\n");
        };

        fwrite($handle, "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n");
        $object(1, '<< /Type /Catalog /Pages 2 0 R >>');
        $object(2, '<< /Type /Pages /Count 1 /Kids [3 0 R] >>');
        $object(3, "<< /Type /Page /Parent 2 0 R /MediaBox {$media} /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>");

        $offsets[4] = ftell($handle);
        fwrite($handle, "4 0 obj\n<< /Type /XObject /Subtype /Image /Width {$image['width']} /Height {$image['height']} "
            . $image['dict'] . ' /Length ' . strlen($image['data']) . " >>\nstream\n");
        fwrite($handle, $image['data']);
        fwrite($handle, "\nendstream\nendobj\n");

        $object(5, '<< /Length ' . strlen($content) . " >>\nstream\n{$content}\nendstream");

        $xref = ftell($handle);
        fwrite($handle, "xref\n0 6\n0000000000 65535 f \n");

        foreach (range(1, 5) as $id) {
            fwrite($handle, sprintf("%010d 00000 n \n", $offsets[$id]));
        }

        fwrite($handle, "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n");
        fclose($handle);
    }

    private static function unreadablePng(): PdfToolException
    {
        return new PdfToolException('invalid_image', 'Não foi possível ler a imagem PNG.', 422);
    }

    private static function tooLarge(): PdfToolException
    {
        return new PdfToolException(
            'image_too_large',
            'A imagem tem pixels demais para converter. Reduza a resolução e tente novamente.',
            422
        );
    }
}

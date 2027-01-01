<?php

declare(strict_types=1);

/**
 * Testes de ponta a ponta da interface (POST /) e da API (/api/v1/), com
 * PDFs sintéticos.
 *
 *   php tests/run.php
 *
 * Sobe o servidor embutido do PHP numa porta livre, com workspace
 * próprio em /dev/shm, e apaga tudo ao terminar. Precisa de qpdf, gs,
 * pdftotext e das extensões curl, gd e openssl.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/Fixtures.php';

$root = dirname(__DIR__);
$tmp  = '/dev/shm/pdf-tools-test-' . bin2hex(random_bytes(4));
$work = $tmp . '/workspace';
$data = $tmp . '/fixtures';

mkdir($work, 0700, true);
mkdir($data, 0700, true);

$port   = random_int(20000, 40000);
$server = proc_open(
    [PHP_BINARY, '-c', $root . '/php-dev.ini', '-S', "127.0.0.1:{$port}", '-t', $root . '/public'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['PDF_TOOLS_TMP' => $work, 'PDF_TOOLS_KEYS' => $tmp . '/chaves.json'] + getenv()
);

file_put_contents($tmp . '/chaves.json', json_encode(['testes' => hash('sha256', 'chave-de-teste')]));

$failures = 0;
$total    = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $total;

    $total++;

    if (!$ok) {
        $failures++;
    }

    echo ($ok ? '  ok    ' : '  FALHA ') . $name . ($ok || $detail === '' ? '' : " — {$detail}") . "\n";
}

/**
 * $fields null = GET. Sem $path, a interface; com $key, o cabeçalho da API.
 *
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function post(int $port, ?array $fields, string $path = '/', ?string $key = null): array
{
    $headers = [];
    $ch      = curl_init("http://127.0.0.1:{$port}{$path}");

    if ($fields !== null) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields]);
    }

    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => $key === null ? [] : ["Authorization: Bearer {$key}"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }

            return strlen($line);
        },
    ]);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

function merge(int $port, array $files, array $passwords = [], ?string $maxBytes = null, array $notices = []): array
{
    $fields = ['operation' => 'merge'];

    foreach ($files as $i => $file) {
        $fields["pdf[{$i}]"]      = new CURLFile($file, 'application/pdf');
        $fields["password[{$i}]"] = $passwords[$i] ?? '';
    }

    foreach ($notices as $i => $notice) {
        $fields["notice[{$i}]"] = $notice;
    }

    if ($maxBytes !== null) {
        $fields['max_bytes'] = $maxBytes;
    }

    return post($port, $fields);
}

function images(int $port, array $files, ?string $maxBytes = null): array
{
    $fields = ['operation' => 'image_to_pdf'];

    foreach ($files as $i => $file) {
        $fields["image[{$i}]"] = new CURLFile($file);
    }

    if ($maxBytes !== null) {
        $fields['max_bytes'] = $maxBytes;
    }

    return post($port, $fields);
}

/** @return array{pages: int, width: float, height: float} */
function pdfInfo(string $file): array
{
    $info = (string) shell_exec('pdfinfo ' . escapeshellarg($file) . ' 2>/dev/null');
    preg_match('/Pages:\s+(\d+)/', $info, $pages);
    preg_match('/Page size:\s+([\d.]+) x ([\d.]+)/', $info, $size);

    return ['pages' => (int) ($pages[1] ?? 0), 'width' => (float) ($size[1] ?? 0), 'height' => (float) ($size[2] ?? 0)];
}

/**
 * Cor dominante (r, g, b ou w de branco) num ponto da primeira página,
 * em frações da largura e altura (0,0 = canto superior esquerdo).
 */
function colorAt(string $file, float $x, float $y): string
{
    $ppm = (string) shell_exec('gs -q -dNOPAUSE -dBATCH -sDEVICE=ppmraw -r20 -dFirstPage=1 -dLastPage=1 -sOutputFile=- ' . escapeshellarg($file) . ' 2>/dev/null');

    if (!preg_match('/^P6\s+(?:#[^\n]*\n\s*)*(\d+)\s+(\d+)\s+255\s/', $ppm, $header)) {
        return '?';
    }

    [$all, $w, $h] = $header;
    $offset = strlen($all) + 3 * ((int) ($y * $h) * $w + (int) ($x * $w));
    [$r, $g, $b] = array_map('ord', str_split(substr($ppm, $offset, 3)));

    return match (true) {
        $r > 200 && $g > 200 && $b > 200 => 'w',
        $r > 150 && $g < 100 && $b < 100 => 'r',
        $b > 150 && $r < 100 && $g < 100 => 'b',
        default                          => "?({$r},{$g},{$b})",
    };
}

function saveResult(string $directory, array $response): string
{
    $file = $directory . '/resultado-' . bin2hex(random_bytes(3)) . '.pdf';
    file_put_contents($file, $response['body']);

    return $file;
}

function pdfText(string $file): string
{
    return (string) shell_exec('pdftotext ' . escapeshellarg($file) . ' - 2>/dev/null');
}

/** Texto numa linha só, sem a hora e sem os dados do certificado, que têm verificação própria. */
function noticeText(string $text): string
{
    return preg_replace(['/[\s\x{A0}]+/u', '/ às \d\d:\d\d|, certificado[^;]*?válido até \d\d\/\d\d\/\d{4}/u'], [' ', ''], $text);
}

function noticeLines(string $file): string
{
    return (string) preg_replace('/[\s\x{A0}]+/u', ' ', pdfText($file));
}

function signatureFieldCount(string $file): int
{
    $json = json_decode((string) shell_exec('qpdf --json --json-key=acroform ' . escapeshellarg($file) . ' 2>/dev/null'), true);

    return count(array_filter(
        $json['acroform']['fields'] ?? [],
        static fn (array $field) => ($field['fieldtype'] ?? '') === '/Sig'
    ));
}

try {
    // Espera o servidor subir.
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(100000);
    }

    $fixtures = new Fixtures($data);
    $date     = "D:20260312101500-03'00'";

    $plain   = $fixtures->pdf('simples', [['text' => 'Documento sem assinatura']]);
    $visible = $fixtures->pdf('assinado-visivel', [
        ['signatures' => [['rect' => [330, 60, 560, 130], 'name' => 'Fulano de Tal', 'date' => $date, 'cn' => 'FULANO DE TAL:98765432100']]],
        ['text' => 'Segunda pagina'],
    ]);
    $hidden = $fixtures->pdf('assinado-invisivel', [
        ['signatures' => [['cn' => 'BELTRANA DA SILVA:12345678901', 'kid' => true]]],
        ['rotate' => 90],
    ]);
    $icp = $fixtures->pdf('assinado-icp', [
        ['signatures' => [
            ['cn' => 'CICLANA DE SOUZA', 'date' => $date, 'icp' => [1 => '15041980' . '11122233344' . str_repeat('0', 32)]],
            ['cn' => 'EMPRESA EXEMPLO LTDA', 'date' => "D:20260313", 'icp' => [3 => '12345678000199']],
        ]],
    ]);

    $responsible = '01011980' . '55566677788' . str_repeat('0', 32);
    $ecnpj = $fixtures->pdf('assinado-ecnpj', [
        ['signatures' => [
            // /Name é a empresa; o responsável do certificado prevalece.
            ['name' => 'EMPRESA EXEMPLO LTDA:12345678000199', 'cn' => 'EMPRESA EXEMPLO LTDA:12345678000199', 'date' => $date,
                'icp' => [2 => "JOS\xC9 RESPONSAVEL", 3 => '12345678000199', 4 => $responsible]],
            // Sem o CPF do responsável, ficam a empresa e o CNPJ.
            ['cn' => 'OUTRA EMPRESA LTDA', 'date' => 'D:20260313', 'icp' => [2 => 'SEM CPF', 3 => '98765432000110']],
        ]],
    ]);

    $encrypted = $data . '/assinado-com-senha.pdf';
    exec('qpdf --encrypt --user-password=abc --owner-password=xyz --bits=256 -- '
        . escapeshellarg($visible) . ' ' . escapeshellarg($encrypted));

    $originalHash = md5_file($visible);

    echo "Merge sem assinatura\n";
    $r = merge($port, [$plain, $plain]);
    check('status 200', $r['status'] === 200, (string) $r['status'] . ' ' . $r['body']);
    check('nenhum assinado', ($r['headers']['x-pdf-signed-documents'] ?? null) === '');
    check('sem compactação', !isset($r['headers']['x-pdf-compression-dpi']));

    echo "Merge em A4\n";
    // Tamanho de cada página, como "595x842".
    $sizes = static function (string $file): array {
        preg_match_all('/Page\s+\d+ size:\s+([\d.]+) x ([\d.]+)(?:.*\n)+?Page\s+\d+ rot:\s+(\d+)/', (string) shell_exec('pdfinfo -f 1 -l 99 ' . escapeshellarg($file)), $m, PREG_SET_ORDER);

        return array_map(static fn (array $p): string => $p[3] % 180 === 0
            ? round((float) $p[1]) . 'x' . round((float) $p[2])
            : round((float) $p[2]) . 'x' . round((float) $p[1]), $m);
    };
    // Largura e altura da primeira ocorrência de uma palavra, como desenhada.
    $word = static function (string $file, string $word): array {
        preg_match('/xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">' . $word . '</', (string) shell_exec('pdftotext -bbox ' . escapeshellarg($file) . ' -'), $m);

        return $m === [] ? [0.0, 0.0] : [$m[3] - $m[1], $m[4] - $m[2]];
    };

    $big    = $fixtures->pdf('grande', [['size' => [1190, 1684], 'text' => 'Gigante', 'link' => true]]);
    $small  = $fixtures->pdf('pequena', [['size' => [420, 800], 'text' => 'Miudinha']]);
    $wide   = $fixtures->pdf('deitada', [['size' => [1600, 900], 'text' => 'Deitada'], ['size' => [842, 1191], 'rotate' => 90, 'text' => 'Girada']]);
    $r      = merge($port, [$big, $small, $wide, $plain]);
    $result = saveResult($data, $r);
    check('todas as páginas em A4, em pé ou deitada', $sizes($result) === ['595x842', '595x842', '842x595', '842x595', '595x842'], $r['status'] . ' ' . implode(' ', $sizes($result)));
    check('página maior é reduzida', abs($word($result, 'Gigante')[0] / $word($big, 'Gigante')[0] - 0.5) < 0.02);
    check('página menor não é ampliada', abs($word($result, 'Miudinha')[0] / $word($small, 'Miudinha')[0] - 1) < 0.02);
    check('link continua no resultado', str_contains((string) shell_exec('qpdf --json ' . escapeshellarg($result)), 'exemplo.invalid'));
    // O link ocupava 40–300 x 750–780 numa folha de 1190x1684: agora na metade.
    preg_match('/"\/Rect": \[\s*([\d.]+),\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)/', (string) shell_exec('qpdf --json ' . escapeshellarg($result)), $rect);
    check('link acompanha a redução', $rect !== [] && abs($rect[1] - 20) < 1 && abs($rect[3] - 150) < 1 && abs($rect[2] - 375) < 1, json_encode($rect));

    // Leitores que fazem OCR na hora só olham as imagens desenhadas direto na página.
    $picture = $data . '/foto-grande.pdf';
    file_put_contents($picture, post($port, ['image[0]' => new CURLFile($fixtures->image('foto-a4', 'jpg', 1200, 1600))], '/api/v1/image-to-pdf', 'chave-de-teste')['body']);
    $poster  = $data . '/poster.pdf';
    exec('gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=pdfwrite -g14170x20000 -r720 -dPDFFitPage -sOutputFile=' . escapeshellarg($poster) . ' ' . escapeshellarg($picture));
    $r       = merge($port, [$poster, $plain]);
    $result  = saveResult($data, $r);
    $listed  = json_decode((string) shell_exec('qpdf --json --json-key=pages ' . escapeshellarg($result)), true);
    check('foto reduzida continua imagem da própria página', $sizes($result)[0] === '595x842' && count($listed['pages'][0]['images'] ?? []) === 1, implode(' ', $sizes($result)));

    $tiled  = $fixtures->pdf('fundo-repetido', [['size' => [1190, 1684], 'pattern' => true]]);
    $result = saveResult($data, merge($port, [$tiled, $plain]));
    // (125, 125) é vermelho no original; reduzido à metade, continua vermelho em (62,5; 62,5).
    check('fundo repetido acompanha a redução', colorAt($result, 62.5 / 595, 1 - 62.5 / 842) === 'r' && colorAt($result, 87.5 / 595, 1 - 87.5 / 842) === 'w');

    $r = post($port, ['pdf[0]' => new CURLFile($big), 'pdf[1]' => new CURLFile($small), 'page_size' => 'original'], '/api/v1/merge', 'chave-de-teste');
    check('page_size=original mantém os tamanhos', $sizes(saveResult($data, $r)) === ['1190x1684', '420x800'], $r['status'] . ' ' . substr($r['body'], 0, 200));
    $r = post($port, ['pdf[0]' => new CURLFile($big), 'pdf[1]' => new CURLFile($small), 'page_size' => 'carta'], '/api/v1/merge', 'chave-de-teste');
    check('page_size desconhecido → 400', $r['status'] === 400 && str_contains($r['body'], 'invalid_request'), $r['status'] . ' ' . $r['body']);

    $bigSigned = $fixtures->pdf('assinado-grande', [['size' => [2480, 3508], 'signatures' => [['rect' => [330, 60, 560, 130], 'name' => 'Fulano de Tal', 'date' => $date, 'cn' => 'FULANO DE TAL:98765432100']]]]);
    $result    = saveResult($data, merge($port, [$bigSigned, $visible]));
    $heights   = [];
    preg_match_all('/yMin="([\d.]+)" xMax="[\d.]+" yMax="([\d.]+)">Assinado</', (string) shell_exec('pdftotext -bbox ' . escapeshellarg($result) . ' -'), $found, PREG_SET_ORDER);
    foreach ($found as $m) {
        $heights[] = $m[2] - $m[1];
    }
    check('assinado grande sai em A4', $sizes($result) === ['595x842', '595x842', '595x842'], implode(' ', $sizes($result)));
    check('aviso continua legível na página reduzida', count($heights) === 3 && min($heights) > 0.85 * max($heights), json_encode($heights));

    echo "Merge com assinaturas\n";
    $r = merge($port, [$plain, $visible, $hidden]);
    check('status 200', $r['status'] === 200, (string) $r['status'] . ' ' . $r['body']);
    check('assinados = 1,2', ($r['headers']['x-pdf-signed-documents'] ?? null) === '1,2');

    $result = saveResult($data, $r);
    $text   = noticeText(pdfText($result));
    $fulano = 'Assinado digitalmente no original em 12/03/2026 por Fulano de Tal (CPF 987.654.321-00).';

    check('nenhum campo de assinatura no resultado', signatureFieldCount($result) === 0);
    check('aviso na faixa das duas páginas', substr_count($text, $fulano) === 2, $text);
    check('carimbo original mantido', substr_count($text, 'ASSINATURA VISIVEL') === 1, $text);
    check('nome e CPF do certificado', str_contains($text, 'Assinado digitalmente no original por BELTRANA DA SILVA (CPF 123.456.789-01).'), $text);
    $full = (string) preg_replace('/[\s\x{A0}]+/u', ' ', pdfText($result));
    check('aviso traz hora e certificado', preg_match('/em 12\/03\/2026 às 10:15 por Fulano de Tal \(CPF 987\.654\.321-00\), certificado, autoassinado, válido até \d\d\/\d\d\/\d{4}\./u', $full) === 1, $full);

    $a3 = $fixtures->pdf('assinado-a3', [['signatures' => [['cn' => 'FULANO DE TAL:98765432100', 'date' => 'D:20260312131500Z', 'policy' => '2.16.76.1.2.3.4']]]]);
    $full = (string) preg_replace('/[\s\x{A0}]+/u', ' ', pdfText(saveResult($data, merge($port, [$a3, $plain]))));
    check('tipo A3 pela política ICP-Brasil, hora no fuso de Brasília', str_contains($full, 'em 12/03/2026 às 10:15 por') && str_contains($full, 'certificado e-CPF A3,'), $full);
    check('sem a frase antiga', !str_contains($text, 'não válida'));

    $r    = merge($port, [$icp, $plain]);
    $text = noticeText(pdfText(saveResult($data, $r)));
    check(
        'e-CPF e e-CNPJ (campos ICP-Brasil), duas assinaturas',
        str_contains($text, 'Assinado digitalmente no original: em 12/03/2026 por CICLANA DE SOUZA (CPF 111.222.333-44); '
            . 'em 13/03/2026 por EMPRESA EXEMPLO LTDA (CNPJ 12.345.678/0001-99).'),
        $text
    );
    $text = noticeText(pdfText(saveResult($data, merge($port, [$ecnpj, $plain]))));
    check(
        'e-CNPJ mostra o responsável; sem os dados dele, a empresa',
        str_contains($text, 'Assinado digitalmente no original: em 12/03/2026 por JOSÉ RESPONSAVEL (CPF 555.666.777-88); '
            . 'em 13/03/2026 por OUTRA EMPRESA LTDA (CNPJ 98.765.432/0001-10).'),
        $text
    );
    $noAppearance = $fixtures->pdf('assinado-sem-aparencia', [
        ['signatures' => [['rect' => [330, 60, 560, 130], 'name' => 'Fulano de Tal', 'date' => $date, 'cn' => 'FULANO DE TAL:98765432100', 'appearance' => false]]],
    ]);
    $text = noticeText(pdfText(saveResult($data, merge($port, [$noAppearance, $plain]))));
    check('sem carimbo original → aviso no local, sem faixa', substr_count($text, $fulano) === 1, $text);

    $link = 'Original assinado e validação em: https://exemplo.invalid/envio.php?v=ABCDEFGHJKMNPQRS';
    $r    = merge($port, [$visible, $plain], [], null, [$link, 'não aparece']);
    $text = noticeText(pdfText(saveResult($data, $r)));
    check('texto do chamador no lugar do aviso', substr_count($text, $link) === 2 && !str_contains($text, 'Assinado digitalmente no original'), $text);
    check('texto ignorado no PDF sem assinatura', !str_contains($text, 'não aparece'), $text);
    check('carimbo mantido com texto do chamador', str_contains($text, 'ASSINATURA VISIVEL'), $text);
    $text = noticeText(pdfText(saveResult($data, merge($port, [$noAppearance, $plain], [], null, [$link]))));
    check('sem carimbo, o texto do chamador vai na faixa', str_contains($text, $link) && !str_contains($text, 'Assinado digitalmente no original'), $text);

    check('upload original intacto', md5_file($visible) === $originalHash);

    echo "Merge com PDF assinado e com senha\n";
    $r = merge($port, [$encrypted, $plain], ['abc', '']);
    check('status 200', $r['status'] === 200, (string) $r['status'] . ' ' . $r['body']);
    check('assinado = 0', ($r['headers']['x-pdf-signed-documents'] ?? null) === '0');

    $r = merge($port, [$plain, $encrypted], ['', 'errada']);
    $error = json_decode($r['body'], true) ?? [];
    check('senha errada → 422 invalid_password [1]', $r['status'] === 422 && ($error['error'] ?? '') === 'invalid_password' && ($error['indices'] ?? []) === [1], $r['body']);

    $r = merge($port, [$plain, $encrypted]);
    $error = json_decode($r['body'], true) ?? [];
    check('sem senha → 422 password_required [1]', $r['status'] === 422 && ($error['error'] ?? '') === 'password_required' && ($error['indices'] ?? []) === [1], $r['body']);

    echo "Tamanho máximo\n";
    $scan     = $fixtures->scannedPdf('digitalizado', 3, 200);
    $scanSize = filesize($scan);
    $limit    = 1024 * 1024;

    $r = merge($port, [$scan, $visible], [], (string) $limit);
    check('status 200', $r['status'] === 200, (string) $r['status'] . ' ' . $r['body']);
    check('compactado (cabeçalho com dpi)', isset($r['headers']['x-pdf-compression-dpi']), json_encode($r['headers']));
    check('dentro do limite', strlen($r['body']) <= $limit, (string) strlen($r['body']));
    check('aviso preservado após compactar', str_contains(pdfText(saveResult($data, $r)), 'Assinado digitalmente no original'));
    echo '        ' . number_format($scanSize / 1048576, 2) . ' MB → ' . number_format(strlen($r['body']) / 1048576, 2)
        . ' MB a ' . ($r['headers']['x-pdf-compression-dpi'] ?? '?') . " dpi\n";

    $r = merge($port, [$scan, $plain], [], (string) ($scanSize * 10));
    check('já cabe → sem compactação', $r['status'] === 200 && !isset($r['headers']['x-pdf-compression-dpi']));

    $r = merge($port, [$scan, $plain], [], '20000');
    $error = json_decode($r['body'], true) ?? [];
    check('não cabe nem a 72 dpi → 422 size_limit_exceeded', $r['status'] === 422 && ($error['error'] ?? '') === 'size_limit_exceeded' && ($error['smallest_bytes'] ?? 0) > 20000, $r['body']);

    $r = merge($port, [$plain, $plain], [], 'abc');
    check('max_bytes inválido → 400', $r['status'] === 400, $r['body']);

    echo "Imagens\n";
    $landscape = $fixtures->image('paisagem', 'jpeg', 800, 400);
    $r = images($port, [$landscape]);
    $file = saveResult($data, $r);
    $info = pdfInfo($file);
    check('JPG → PDF de uma página A4 deitada', $r['status'] === 200 && $info['pages'] === 1 && round($info['width']) == 842 && round($info['height']) == 595, $r['status'] . ' ' . json_encode($info) . ' ' . substr($r['body'], 0, 200));
    check('JPG sem recompressão', str_contains($r['body'], '/DCTDecode') && str_contains($r['body'], substr((string) file_get_contents($landscape), 200, 64)));
    check('vermelho à esquerda, azul à direita', colorAt($file, 0.3, 0.5) . colorAt($file, 0.7, 0.5) === 'rb', colorAt($file, 0.3, 0.5) . colorAt($file, 0.7, 0.5));

    // EXIF 6 = girar 90° no sentido horário: a esquerda da imagem gravada vai para cima.
    $rotated = $fixtures->image('girada', 'jpeg', 800, 400, 6);
    $file = saveResult($data, images($port, [$rotated]));
    $info = pdfInfo($file);
    check('orientação EXIF aplicada (página em pé, vermelho em cima)', round($info['width']) == 595 && colorAt($file, 0.5, 0.3) . colorAt($file, 0.5, 0.7) === 'rb', json_encode($info) . ' ' . colorAt($file, 0.5, 0.3) . colorAt($file, 0.5, 0.7));

    $rotated8 = $fixtures->image('girada-8', 'jpeg', 800, 400, 8);
    $file = saveResult($data, images($port, [$rotated8]));
    check('orientação EXIF 8 (vermelho embaixo)', colorAt($file, 0.5, 0.3) . colorAt($file, 0.5, 0.7) === 'br', colorAt($file, 0.5, 0.3) . colorAt($file, 0.5, 0.7));

    foreach (['png', 'png-alpha', 'png-palette', 'png-gray', 'png-interlaced'] as $type) {
        $png  = $fixtures->image($type, $type, 600, 800);
        $r    = images($port, [$png]);
        $file = saveResult($data, $r);
        $seen = colorAt($file, 0.3, 0.5) . colorAt($file, 0.7, 0.5);
        $want = match ($type) {
            'png-alpha' => 'rw',
            'png-gray'  => '?(76,76,76)?(29,29,29)',  // luminância do vermelho e do azul
            default     => 'rb',
        };
        check("{$type} → PDF", $r['status'] === 200 && pdfInfo($file)['pages'] === 1 && $seen === $want, $r['status'] . ' ' . $seen . ' ' . substr($r['body'], 0, 200));
    }

    $r = images($port, [$landscape, $fixtures->image('png-2', 'png', 300, 300), $rotated]);
    check('várias imagens → uma página cada', $r['status'] === 200 && pdfInfo(saveResult($data, $r))['pages'] === 3, $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = merge($port, [$visible, $landscape, $plain]);
    $info = pdfInfo(saveResult($data, $r));
    check('unir PDF + imagem + PDF', $r['status'] === 200 && $info['pages'] === 4 && ($r['headers']['x-pdf-signed-documents'] ?? null) === '0', $r['status'] . ' ' . json_encode($info) . ' ' . substr($r['body'], 0, 200));

    $notPdf = $data . '/texto.pdf';
    file_put_contents($notPdf, 'isto não é um PDF');
    $r = merge($port, [$plain, $notPdf]);
    $error = json_decode($r['body'], true) ?? [];
    check('arquivo inválido no unir → invalid_file [1]', $r['status'] === 400 && ($error['error'] ?? '') === 'invalid_file' && ($error['indices'] ?? []) === [1], $r['body']);

    $r = images($port, [$plain]);
    $error = json_decode($r['body'], true) ?? [];
    check('PDF em imagem para PDF → invalid_image', $r['status'] === 400 && ($error['error'] ?? '') === 'invalid_image', $r['body']);

    $noisy = $data . '/foto-ruidosa.jpg';
    $img = imagecreatetruecolor(2400, 3200);
    for ($i = 0; $i < 2400 * 3200 / 8; $i++) {
        imagesetpixel($img, random_int(0, 2399), random_int(0, 3199), random_int(0, 0xFFFFFF));
    }
    imagejpeg($img, $noisy, 95);
    imagedestroy($img);
    $r = images($port, [$noisy], (string) intdiv(filesize($noisy), 3));
    check('imagem para PDF com max_bytes compacta', $r['status'] === 200 && isset($r['headers']['x-pdf-compression-dpi']) && strlen($r['body']) <= intdiv(filesize($noisy), 3), $r['status'] . ' ' . json_encode($r['headers']) . ' ' . substr($r['body'], 0, 200));

    echo "Outras operações\n";
    $r = post($port, ['operation' => 'compress', 'level' => 'alta', 'pdf' => new CURLFile($scan, 'application/pdf')]);
    check('compactar → 200 e menor', $r['status'] === 200 && strlen($r['body']) < $scanSize, (string) $r['status']);

    $r = post($port, ['operation' => 'compress', 'level' => 'media', 'pdf' => new CURLFile($visible, 'application/pdf')]);
    $file = saveResult($data, $r);
    $text = noticeText(pdfText($file));
    check(
        'compactar PDF assinado → aviso, carimbo mantido, sem campo',
        $r['status'] === 200 && ($r['headers']['x-pdf-signed-documents'] ?? null) === '0'
            && substr_count($text, $fulano) === 2 && str_contains($text, 'ASSINATURA VISIVEL') && signatureFieldCount($file) === 0,
        $r['status'] . ' ' . json_encode($r['headers']) . ' ' . $text
    );

    $r = post($port, ['operation' => 'compress', 'level' => 'media', 'password' => 'abc', 'pdf' => new CURLFile($encrypted, 'application/pdf')]);
    check('compactar PDF assinado com senha → aviso', $r['status'] === 200 && ($r['headers']['x-pdf-signed-documents'] ?? null) === '0'
        && str_contains(noticeText(pdfText(saveResult($data, $r))), $fulano), $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = post($port, ['operation' => 'compress', 'level' => 'baixa', 'max_bytes' => (string) $limit, 'pdf' => new CURLFile($scan, 'application/pdf')]);
    check('compactar com max_bytes → dentro do limite, com dpi', $r['status'] === 200 && strlen($r['body']) <= $limit && isset($r['headers']['x-pdf-compression-dpi']), $r['status'] . ' ' . json_encode($r['headers']));

    $r = post($port, ['operation' => 'compress', 'max_bytes' => (string) ($scanSize * 2), 'pdf' => new CURLFile($scan, 'application/pdf')]);
    check('compactar com max_bytes que já cabe → arquivo sem compactar', $r['status'] === 200 && strlen($r['body']) === $scanSize && !isset($r['headers']['x-pdf-compression-dpi']), $r['status'] . ' ' . strlen($r['body']));

    $r = post($port, ['operation' => 'compress', 'max_bytes' => '20000', 'pdf' => new CURLFile($scan, 'application/pdf')]);
    $error = json_decode($r['body'], true) ?? [];
    check('compactar sem caber nem a 72 dpi → 422 size_limit_exceeded', $r['status'] === 422 && ($error['error'] ?? '') === 'size_limit_exceeded', $r['body']);

    $r = post($port, ['operation' => 'compress', 'max_bytes' => '-5', 'pdf' => new CURLFile($scan, 'application/pdf')]);
    check('compactar com max_bytes inválido → 400', $r['status'] === 400, $r['body']);

    $r = post($port, ['operation' => 'compress', 'level' => 'media', 'pdf' => new CURLFile($plain, 'application/pdf')]);
    check('compactar sem assinatura → nenhum assinado', $r['status'] === 200 && ($r['headers']['x-pdf-signed-documents'] ?? null) === '');

    $r = post($port, ['operation' => 'remove_password', 'password' => 'abc', 'pdf' => new CURLFile($encrypted, 'application/pdf')]);
    $file = saveResult($data, $r);
    check('remover senha → 200', $r['status'] === 200, (string) $r['status'] . ' ' . $r['body']);
    check(
        'remover senha de PDF assinado → aviso, sem senha, sem campo',
        ($r['headers']['x-pdf-signed-documents'] ?? null) === '0'
            && str_contains(noticeText(pdfText($file)), $fulano)
            && signatureFieldCount($file) === 0
            && !str_contains((string) shell_exec('qpdf --show-encryption ' . escapeshellarg($file) . ' 2>&1'), 'R ='),
        json_encode($r['headers'])
    );

    $r = post($port, ['operation' => 'remove_password', 'password' => 'senha-errada', 'pdf' => new CURLFile($encrypted, 'application/pdf')]);
    $error = json_decode($r['body'], true) ?? [];
    check('remover senha de assinado com senha errada → invalid_password', $r['status'] === 422 && ($error['error'] ?? '') === 'invalid_password', $r['body']);

    $plainEncrypted = $data . '/simples-com-senha.pdf';
    exec('qpdf --encrypt --user-password=abc --owner-password=xyz --bits=256 -- ' . escapeshellarg($plain) . ' ' . escapeshellarg($plainEncrypted));
    $r = post($port, ['operation' => 'remove_password', 'password' => 'abc', 'pdf' => new CURLFile($plainEncrypted, 'application/pdf')]);
    check('remover senha sem assinatura → nenhum assinado', $r['status'] === 200 && ($r['headers']['x-pdf-signed-documents'] ?? null) === '', $r['status'] . ' ' . $r['body']);

    echo "Preparar arquivo recebido\n";
    $prepare = static function (string $file, array $passwords = [], ?string $maxBytes = null) use ($port): array {
        $fields = ['file' => new CURLFile($file)];
        foreach ($passwords as $i => $password) {
            $fields["password[{$i}]"] = $password;
        }
        if ($maxBytes !== null) {
            $fields['max_bytes'] = $maxBytes;
        }

        return post($port, $fields, '/api/v1/prepare', 'chave-de-teste');
    };
    $r = $prepare($plain);
    check('PDF comum volta igual', $r['status'] === 200 && $r['body'] === file_get_contents($plain), $r['status'] . ' ' . substr($r['body'], 0, 200));
    $r = $prepare($plainEncrypted, ['errada', 'abc']);
    $file = saveResult($data, $r);
    check('sai sem senha, achada entre as tentadas', $r['status'] === 200 && !str_contains((string) file_get_contents($file), '/Encrypt') && pdfInfo($file)['pages'] === 1, $r['status'] . ' ' . substr($r['body'], 0, 200));
    $r = $prepare($plainEncrypted, ['errada']);
    check('nenhuma senha abre → password_required', $r['status'] === 422 && str_contains($r['body'], 'password_required'), $r['body']);
    $r = $prepare($encrypted, ['abc']);
    check('assinado com senha volta sem alteração', $r['status'] === 200 && $r['body'] === file_get_contents($encrypted));
    $r = $prepare($encrypted, [], '10');
    check('assinado acima do limite não é compactado', $r['status'] === 422 && str_contains($r['body'], 'size_limit_exceeded'), $r['body']);
    $large = $fixtures->image('foto-grande', 'jpg', 3000, 4000);
    $r = $prepare($large);
    $file = saveResult($data, $r);
    check('foto grande vira PDF A4, reduzida a 2480 px', $r['status'] === 200 && preg_match('/\s1860\s+2480\s/', (string) shell_exec('pdfimages -list ' . escapeshellarg($file))) === 1 && round(pdfInfo($file)['width']) === 595.0, $r['status'] . ' ' . shell_exec('pdfimages -list ' . escapeshellarg($file)));
    $r = $prepare($fixtures->image('foto-pequena', 'png', 600, 800));
    check('foto pequena não é alterada', $r['status'] === 200 && preg_match('/\s600\s+800\s/', (string) shell_exec('pdfimages -list ' . escapeshellarg(saveResult($data, $r)))) === 1);

    echo "Girar páginas\n";
    $rotations = static function (string $file, string $password = ''): string {
        $out = (string) shell_exec('pdfinfo -f 1 -l 99 ' . ($password === '' ? '' : '-upw ' . escapeshellarg($password) . ' ') . escapeshellarg($file) . ' 2>/dev/null');
        preg_match_all('/Page\s+\d+ rot:\s+(\d+)/', $out, $m);

        return implode(',', $m[1]);
    };
    $rotate = static fn (string $file, string $angle, string $pages = '', string $password = ''): array =>
        post($port, ['operation' => 'rotate', 'angle' => $angle, 'pages' => $pages, 'password' => $password, 'pdf' => new CURLFile($file)]);

    $r = $rotate($plain, '90');
    check('todas as páginas 90°', $r['status'] === 200 && $rotations(saveResult($data, $r)) === '90' && ($r['headers']['x-pdf-signed-documents'] ?? null) === '', $r['status'] . ' ' . $r['body']);

    // $hidden: página 2 já tinha /Rotate 90.
    $r = $rotate($hidden, '180', ' 2 ');
    $file = saveResult($data, $r);
    check('só a página 2, somando ao giro existente; assinado recebe aviso', $r['status'] === 200 && $rotations($file) === '0,270'
        && ($r['headers']['x-pdf-signed-documents'] ?? null) === '0' && signatureFieldCount($file) === 0
        && str_contains(noticeText(pdfText($file)), 'BELTRANA DA SILVA'), $r['status'] . ' ' . $rotations($file) . ' ' . json_encode($r['headers']));

    $r = $rotate($visible, '270', '1-2');
    check('intervalo 1-2, 270°', $r['status'] === 200 && $rotations(saveResult($data, $r)) === '270,270', $r['status'] . ' ' . $r['body']);

    $r = $rotate($plainEncrypted, '90', '', 'abc');
    $file = saveResult($data, $r);
    exec('qpdf --is-encrypted ' . escapeshellarg($file), $ignored, $encryptedExit);
    check('PDF com senha: gira e mantém a senha', $r['status'] === 200 && $encryptedExit === 0 && $rotations($file, 'abc') === '90', $r['status'] . ' ' . $r['body']);

    $r = $rotate($plainEncrypted, '90');
    $error = json_decode($r['body'], true) ?? [];
    check('sem senha → password_required', $r['status'] === 422 && ($error['error'] ?? '') === 'password_required', $r['body']);

    $r = $rotate($visible, '3', '1-2');
    check('ângulo inválido → 400', $r['status'] === 400, $r['body']);

    foreach (['3' => 'fora do documento', '2-1' => 'invertido', '1;2' => 'formato', '0' => 'página zero'] as $pages => $why) {
        $r = $rotate($visible, '90', (string) $pages);
        $error = json_decode($r['body'], true) ?? [];
        check("páginas {$pages} ({$why}) → invalid_pages", $r['status'] === 400 && ($error['error'] ?? '') === 'invalid_pages', $r['body']);
    }

    echo "Separar páginas\n";
    $split = static fn (string $file, string $pages, string $password = '', ?string $maxBytes = null): array =>
        post($port, ['operation' => 'split', 'pages' => $pages, 'password' => $password, 'pdf' => new CURLFile($file)]
            + ($maxBytes === null ? [] : ['max_bytes' => $maxBytes]));
    // Só as páginas do texto, na ordem em que saíram.
    $pageTexts = static function (string $file): string {
        preg_match_all('/Folha (\d)/', pdfText($file), $m);

        return implode(',', $m[1]);
    };
    $sheets = $fixtures->pdf('folhas', [['text' => 'Folha 1'], ['text' => 'Folha 2'], ['text' => 'Folha 3', 'rotate' => 90], ['text' => 'Folha 4'], ['text' => 'Folha 5']]);

    $r = $split($sheets, ' 1, 3-4 ');
    $file = saveResult($data, $r);
    check('páginas 1,3-4, mantendo o giro', $r['status'] === 200 && $pageTexts($file) === '1,3,4' && $rotations($file) === '0,90,0'
        && ($r['headers']['x-pdf-signed-documents'] ?? null) === '', $r['status'] . ' ' . $pageTexts($file));
    exec('qpdf --qdf --object-streams=disable ' . escapeshellarg($file) . ' -', $raw);
    check('conteúdo das páginas de fora não vai junto', !preg_match('/Folha [25]/', implode("\n", $raw)));
    check('o original não muda', $pageTexts($sheets) === '1,2,3,4,5');

    $r = $split($sheets, '5,2');
    check('ordem escrita é respeitada', $r['status'] === 200 && $pageTexts(saveResult($data, $r)) === '5,2', $r['status'] . ' ' . $r['body']);

    // A assinatura fica na página 1; separar só a 2 ainda leva o aviso.
    $signedSheets = $fixtures->pdf('folhas-assinadas', [
        ['text' => 'Folha 1', 'signatures' => [['rect' => [40, 100, 240, 160], 'name' => 'CICRANO DE SOUZA', 'date' => 'D:20260312101500']]],
        ['text' => 'Folha 2'],
    ]);
    $r = $split($signedSheets, '2');
    $file = saveResult($data, $r);
    check('assinado: aviso mesmo sem a página da assinatura', $r['status'] === 200 && $pageTexts($file) === '2'
        && ($r['headers']['x-pdf-signed-documents'] ?? null) === '0' && signatureFieldCount($file) === 0
        && str_contains(noticeText(pdfText($file)), 'CICRANO DE SOUZA'), $r['status'] . ' ' . json_encode($r['headers']));

    $sheetsEncrypted = $data . '/folhas-senha.pdf';
    exec('qpdf --encrypt --user-password=abc --owner-password=xyz --bits=256 -- ' . escapeshellarg($sheets) . ' ' . escapeshellarg($sheetsEncrypted));
    $r = $split($sheetsEncrypted, '2', 'abc');
    $file = saveResult($data, $r);
    exec('qpdf --is-encrypted ' . escapeshellarg($file), $ignored, $splitExit);
    check('PDF com senha: sai sem ela', $r['status'] === 200 && $splitExit === 2 && $pageTexts($file) === '2', $r['status'] . ' ' . $r['body']);
    $r = $split($sheetsEncrypted, '2');
    check('sem senha → password_required', $r['status'] === 422 && (json_decode($r['body'], true)['error'] ?? '') === 'password_required', $r['body']);

    foreach (['' => 'vazio', '6' => 'fora do documento', '3-2' => 'invertido', 'a' => 'formato'] as $pages => $why) {
        $r = $split($sheets, (string) $pages);
        check("separar \"{$pages}\" ({$why}) → invalid_pages", $r['status'] === 400 && (json_decode($r['body'], true)['error'] ?? '') === 'invalid_pages', $r['body']);
    }

    $scanned = $fixtures->scannedPdf('separar-digitalizado', 3, 200);
    $half = (int) (filesize($scanned) / 4);
    $r = $split($scanned, '2', '', (string) $half);
    check('max_bytes compacta o recorte', $r['status'] === 200 && strlen($r['body']) <= $half && ($r['headers']['x-pdf-compression-dpi'] ?? '') !== '', $r['status'] . ' ' . strlen($r['body']) . " {$half} " . json_encode($r['headers']));
    $r = $split($scanned, '2', '', '100');
    check('limite impossível → size_limit_exceeded', $r['status'] === 422 && (json_decode($r['body'], true)['error'] ?? '') === 'size_limit_exceeded', substr($r['body'], 0, 200));

    echo "Informações\n";
    $info = static function (string $file, ?string $password = null) use ($port): array {
        $fields = ['operation' => 'info', 'pdf' => new CURLFile($file)];

        if ($password !== null) {
            $fields['password'] = $password;
        }

        $r = post($port, $fields);

        return [$r['status'], json_decode($r['body'], true) ?? [], $r];
    };

    [$status, $i] = $info($plain);
    check('PDF simples', $status === 200 && $i['pages'] === 1 && $i['bytes'] === filesize($plain) && $i['encrypted'] === false
        && $i['password_required'] === false && $i['permissions'] === null && $i['signed'] === false && $i['signatures'] === [], json_encode($i));

    [$status, $i] = $info($icp);
    check('duas assinaturas ICP-Brasil', $status === 200 && $i['signed'] === true && $i['signatures'] === [
        ['name' => 'CICLANA DE SOUZA', 'document' => 'CPF 111.222.333-44', 'date' => '2026-03-12', 'visible' => false],
        ['name' => 'EMPRESA EXEMPLO LTDA', 'document' => 'CNPJ 12.345.678/0001-99', 'date' => '2026-03-13', 'visible' => false],
    ], json_encode($i, JSON_UNESCAPED_UNICODE));

    [$status, $i] = $info($visible);
    check('assinatura com carimbo visível', $status === 200 && $i['pages'] === 2 && ($i['signatures'][0]['visible'] ?? null) === true
        && ($i['signatures'][0]['name'] ?? '') === 'Fulano de Tal', json_encode($i, JSON_UNESCAPED_UNICODE));

    [$status, $i] = $info($encrypted);
    check('com senha, sem informar → só tamanho e criptografia', $status === 200 && $i['encrypted'] === true && $i['password_required'] === true
        && $i['pages'] === null && $i['signatures'] === null && $i['signed'] === null, json_encode($i));

    [$status, $i] = $info($encrypted, 'abc');
    check('com senha certa → tudo', $status === 200 && $i['pages'] === 2 && $i['signed'] === true && is_array($i['permissions']), json_encode($i));

    [$status, $i] = $info($encrypted, 'errada');
    check('senha errada → 422 invalid_password', $status === 422 && ($i['error'] ?? '') === 'invalid_password', json_encode($i));

    $restricted = $data . '/restrito.pdf';
    exec('qpdf --encrypt --user-password= --owner-password=xyz --bits=256 --print=none --extract=n -- ' . escapeshellarg($plain) . ' ' . escapeshellarg($restricted));
    [$status, $i] = $info($restricted, 'qualquer');
    check('só senha de proprietário → permissões', $status === 200 && $i['encrypted'] === true && $i['password_required'] === false && $i['pages'] === 1
        && $i['permissions'] === ['print' => false, 'copy' => false, 'modify' => true, 'annotate' => true, 'forms' => true, 'assemble' => true], json_encode($i));

    [$status, $i] = $info($landscape);
    check('imagem → 400 invalid_pdf', $status === 400 && ($i['error'] ?? '') === 'invalid_pdf', json_encode($i));

    // As chamadas do Tiro a Tiro (processo_pdf.php e pdf_senha.php).
    echo "API v1\n";
    $api = static function (string $route, ?array $fields = null, ?string $key = 'chave-de-teste') use ($port): array {
        $r = post($port, $fields, '/api/v1/' . $route, $key);
        $r['error'] = json_decode($r['body'], true) ?? [];

        return $r;
    };

    $r = $api('health');
    check('health com a chave', $r['status'] === 200 && $r['error'] === ['status' => 'ok', 'client' => 'testes'], $r['body']);

    foreach ([null, 'errada'] as $key) {
        $r = $api('merge', ['x' => '1'], $key);
        check(($key ?? 'sem') . ' chave → 401', $r['status'] === 401 && ($r['error']['error'] ?? '') === 'unauthorized'
            && ($r['headers']['www-authenticate'] ?? '') === 'Bearer', $r['body']);
    }

    $r = $api('nada', ['x' => '1']);
    check('rota inexistente → 404', $r['status'] === 404 && ($r['error']['error'] ?? '') === 'not_found', $r['body']);
    $r = $api('merge');
    check('GET no merge → 405', $r['status'] === 405 && ($r['error']['error'] ?? '') === 'method_not_allowed', $r['body']);

    $r = $api('merge', [
        'pdf[0]' => new CURLFile($visible), 'password[0]' => '', 'notice[0]' => 'Texto do chamador',
        'pdf[1]' => new CURLStringFile((string) file_get_contents($plain), 'parte.pdf', 'application/pdf'), 'password[1]' => '', 'notice[1]' => '',
        'max_bytes' => (string) $limit,
    ]);
    check('merge com notice[] e max_bytes', $r['status'] === 200 && ($r['headers']['x-pdf-signed-documents'] ?? null) === '0'
        && str_contains(pdfText(saveResult($data, $r)), 'Texto do chamador'), $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = $api('info', ['pdf' => new CURLFile($encrypted), 'password' => '']);
    check('info de PDF com senha', $r['status'] === 200 && ($r['error']['password_required'] ?? null) === true, $r['body']);

    $r = $api('remove-password', ['pdf' => new CURLFile($plainEncrypted), 'password' => 'abc']);
    check('remove-password devolve o PDF', $r['status'] === 200 && str_starts_with($r['body'], '%PDF'), substr($r['body'], 0, 200));
    $r = $api('remove-password', ['pdf' => new CURLFile($plainEncrypted), 'password' => 'errada']);
    check('remove-password com senha errada → 422', $r['status'] === 422 && ($r['error']['error'] ?? '') === 'invalid_password', $r['body']);

    foreach (['image-to-pdf' => ['image[0]' => new CURLFile($landscape)], 'compress' => ['pdf' => new CURLFile($plain)], 'rotate' => ['pdf' => new CURLFile($plain), 'angle' => '90'], 'split' => ['pdf' => new CURLFile($plain), 'pages' => '1']] as $route => $fields) {
        $r = $api($route, $fields);
        check("{$route} pela API", $r['status'] === 200 && str_starts_with($r['body'], '%PDF'), substr($r['body'], 0, 200));
    }

    $many = [];
    for ($i = 0; $i < 21; $i++) {
        $many["pdf[{$i}]"] = new CURLFile($plain);
    }
    $r = $api('merge', $many);
    check('mais de 20 arquivos → 400, sem descartar nenhum', $r['status'] === 400 && ($r['error']['error'] ?? '') === 'invalid_request', $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = $api('merge', ['pdf[0]' => new CURLFile($plain), 'pdf[1]' => new CURLFile($plainEncrypted), 'password[1]' => 'abc']);
    check('password[1] sozinho vale para o segundo arquivo', $r['status'] === 200, $r['status'] . ' ' . substr($r['body'], 0, 200));

    $corrupt = $data . '/corrompido.pdf';
    file_put_contents($corrupt, "%PDF-1.7\nlixo");
    $r = $api('remove-password', ['pdf' => new CURLFile($corrupt)]);
    check('remove-password em PDF corrompido → 422 invalid_pdf', $r['status'] === 422 && ($r['error']['error'] ?? '') === 'invalid_pdf', $r['body']);

    $ownerOnly = $data . '/so-proprietario.pdf';
    exec('qpdf --encrypt --user-password= --owner-password=xyz --bits=256 -- ' . escapeshellarg($plain) . ' ' . escapeshellarg($ownerOnly));
    $r = $api('merge', ['pdf[0]' => new CURLFile($plain), 'pdf[1]' => new CURLFile($ownerOnly), 'password[1]' => 'qualquer']);
    check('merge ignora senha de PDF que abre sem ela', $r['status'] === 200, $r['status'] . ' ' . substr($r['body'], 0, 200));

    echo "Assinar PDF avulso (bilhete)\n";
    $screen = static fn (array $fields) => post($port, $fields, '/assinatura');
    // O programa do computador: sem chave, só o bilhete no cabeçalho.
    $program = static function (string $token, string $action, ?string $body = null) use ($port): array {
        $ch = curl_init("http://127.0.0.1:{$port}/assinatura?acao={$action}");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ["X-Assinatura-Token: {$token}", 'Content-Type: application/octet-stream']]
            + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
        $answer = (string) curl_exec($ch);

        return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $answer, 'json' => json_decode($answer, true) ?? []];
    };
    $desk = $work . '-bilhetes';
    $r = $screen(['acao' => 'abrir', 'pdf' => new CURLFile($plain, 'application/pdf', 'meu contrato.pdf')]);
    $opened = json_decode($r['body'], true) ?? [];
    $ticket = $opened['bilhete'] ?? '';
    check('abrir devolve o bilhete e as páginas', $r['status'] === 200 && preg_match('/^[0-9a-f]{64}$/', $ticket) === 1 && ($opened['paginas'] ?? 0) === 1, $r['status'] . ' ' . substr($r['body'], 0, 200));
    check('a pasta do bilhete não leva o código', is_dir($desk . '/' . hash('sha256', $ticket)) && !is_dir($desk . '/' . $ticket));
    $r = $screen(['acao' => 'pagina', 'bilhete' => $ticket, 'pagina' => '1']);
    check('a tela recebe a imagem da página', $r['status'] === 200 && str_starts_with($r['body'], "\x89PNG"), (string) $r['status']);
    check('programa antes do lugar escolhido é recusado', $program($ticket, 'preparar', '{"nome":"X"}')['status'] === 400);
    $r = $screen(['acao' => 'lugar', 'bilhete' => $ticket, 'stamp_page' => '1', 'stamp_x' => '0.2', 'stamp_y' => '0.6']);
    check('a tela guarda o lugar', $r['status'] === 200, $r['body']);
    $r = $program($ticket, 'dados');
    check('programa vê o nome do arquivo', $r['status'] === 200 && $r['json'] === ['avulso' => true, 'arquivo' => 'meu contrato.pdf'], $r['body']);
    check('programa recebe o PDF original', $program($ticket, 'pdf')['body'] === file_get_contents($plain));
    $r = $program($ticket, 'preparar', (string) json_encode(['nome' => 'FULANO DE TAL:98765432100']));
    $bytes = $r['body'];
    check('programa recebe o preparado com o carimbo', $r['status'] === 200 && preg_match('/\/ByteRange \[0 (\d+) (\d+) (\d+)/', $bytes, $m) === 1, substr($r['body'], 0, 200));
    file_put_contents("$data/avulso.bin", substr($bytes, 0, (int) ($m[1] ?? 0)) . substr($bytes, (int) ($m[2] ?? 0)));
    exec('openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=FULANO DE TAL" -keyout ' . escapeshellarg("$data/avulso.key") . ' -out ' . escapeshellarg("$data/avulso.pem") . ' 2>/dev/null');
    exec('openssl cms -sign -binary -cades -md sha256 -outform DER -signer ' . escapeshellarg("$data/avulso.pem") . ' -inkey ' . escapeshellarg("$data/avulso.key")
        . ' -in ' . escapeshellarg("$data/avulso.bin") . ' -out ' . escapeshellarg("$data/avulso.der"));
    check('baixar antes de assinar é recusado', $screen(['acao' => 'baixar', 'bilhete' => $ticket])['status'] === 400);
    $r = $program($ticket, 'fechar', 'lixo');
    check('assinatura ilegível é recusada, com a mensagem em "erro"', $r['status'] === 400 && isset($r['json']['erro']), $r['body']);
    $r = $program($ticket, 'fechar', (string) file_get_contents("$data/avulso.der"));
    check('programa fecha a assinatura', $r['status'] === 200 && ($r['json']['assinado_por'] ?? '') === 'FULANO DE TAL', $r['body']);
    check('bilhete assinado não serve de novo ao programa', $program($ticket, 'pdf')['status'] === 404);
    $r = $screen(['acao' => 'situacao', 'bilhete' => $ticket]);
    check('a tela sabe quem assinou', str_contains($r['body'], 'FULANO DE TAL'), $r['body']);
    $r = $screen(['acao' => 'baixar', 'bilhete' => $ticket]);
    $signedFile = saveResult($data, $r);
    check('a tela baixa o assinado com o nome do original', $r['status'] === 200 && str_contains($r['headers']['content-disposition'] ?? '', 'meu contrato-assinado.pdf')
        && $api('sign-verify', ['pdf' => new CURLFile($signedFile)])['status'] === 200 && str_contains(noticeLines($signedFile), 'Documento assinado digitalmente'), $r['status'] . ' ' . json_encode($r['headers']));
    check('depois de baixar, nada fica', glob($desk . '/*') === [] && $screen(['acao' => 'baixar', 'bilhete' => $ticket])['status'] === 404);

    $r = $screen(['acao' => 'abrir', 'pdf' => new CURLFile($signedFile)]);
    check('PDF já assinado não abre', $r['status'] === 400 && str_contains($r['body'], 'already_signed'), $r['body']);
    $r = $screen(['acao' => 'abrir', 'pdf' => new CURLFile($plainEncrypted)]);
    check('PDF com senha de abertura não abre', $r['status'] >= 400 && $r['status'] < 500 && glob($desk . '/*') === [], $r['body']);
    $ticket = json_decode($screen(['acao' => 'abrir', 'pdf' => new CURLFile($plain)])['body'], true)['bilhete'] ?? '';
    touch($desk . '/' . hash('sha256', $ticket), time() - 700);
    check('bilhete vencido é apagado', $screen(['acao' => 'situacao', 'bilhete' => $ticket])['status'] === 404 && glob($desk . '/*') === []);
    $ticket = json_decode($screen(['acao' => 'abrir', 'pdf' => new CURLFile($plain)])['body'], true)['bilhete'] ?? '';
    $screen(['acao' => 'cancelar', 'bilhete' => $ticket]);
    check('cancelar apaga o PDF', glob($desk . '/*') === []);
    check('bilhete inventado', $program(str_repeat('a', 64), 'pdf')['status'] === 404 && $screen(['acao' => 'pagina', 'bilhete' => '../x'])['status'] === 404);

    echo "Assinatura com a chave fora do servidor\n";
    $fields = ['pdf' => new CURLFile($plain), 'text' => 'Assinado por FULANO DE TAL', 'name' => 'FULANO DE TAL'];
    $r = $api('sign-prepare', $fields);
    $prepared = saveResult($data, $r);
    $bytes = (string) file_get_contents($prepared);
    check('sign-prepare escreve a margem e reserva o espaço', $r['status'] === 200 && str_contains(pdfText($prepared), 'FULANO')
        && preg_match('/\/ByteRange \[0 (\d+) (\d+) (\d+)/', $bytes, $m) === 1 && (int) $m[2] + (int) $m[3] === strlen($bytes), $r['status'] . ' ' . substr($r['body'], 0, 200));

    file_put_contents("$data/assinar.bin", substr($bytes, 0, (int) $m[1]) . substr($bytes, (int) $m[2]));
    exec('openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=FULANO DE TAL" -keyout ' . escapeshellarg("$data/chave.pem") . ' -out ' . escapeshellarg("$data/cert.pem") . ' 2>/dev/null');
    exec('openssl cms -sign -binary -cades -md sha256 -outform DER -signer ' . escapeshellarg("$data/cert.pem") . ' -inkey ' . escapeshellarg("$data/chave.pem")
        . ' -in ' . escapeshellarg("$data/assinar.bin") . ' -out ' . escapeshellarg("$data/assinatura.der"));
    $signature = base64_encode((string) file_get_contents("$data/assinatura.der"));

    $r = $api('sign-finish', ['pdf' => new CURLFile($prepared), 'signature' => $signature]);
    $signed = saveResult($data, $r);
    exec('pdfsig ' . escapeshellarg($signed) . ' 2>&1', $report);
    $report = implode("\n", $report);
    check('sign-finish entrega assinatura válida sobre o documento todo', $r['status'] === 200 && str_contains($report, 'Signature is Valid')
        && str_contains($report, 'Total document signed'), $r['status'] . ' ' . substr($report, 0, 300));

    $r = $api('sign-verify', ['pdf' => new CURLFile($signed)]);
    $check = json_decode($r['body'], true);
    check('sign-verify confere e diz quem assinou', $r['status'] === 200 && ($check['signer'] ?? '') === 'FULANO DE TAL'
        && ($check['issuer_organizations'] ?? null) === [], $r['status'] . ' ' . substr($r['body'], 0, 200));

    $tampered    = (string) file_get_contents($signed);
    $tampered[5] = '9';
    file_put_contents("$data/alterado.pdf", $tampered);
    file_put_contents("$data/acrescido.pdf", file_get_contents($signed) . 'x');

    foreach (['alterado' => "$data/alterado.pdf", 'acrescido' => "$data/acrescido.pdf", 'sem assinatura' => $plain] as $case => $file) {
        $r = $api('sign-verify', ['pdf' => new CURLFile($file)]);
        check("sign-verify recusa PDF $case", $r['status'] === 400 && ($r['error']['error'] ?? '') === 'invalid_signature', $r['body']);
    }

    exec('cd ' . escapeshellarg($data) . ' && openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/O=ICP-Brasil/CN=AC TESTE" -keyout ac.key -out ac.pem 2>/dev/null'
        . ' && openssl req -x509 -CA ac.pem -CAkey ac.key -newkey rsa:2048 -nodes -days 2 -subj "/O=ICP-Brasil/CN=FULANO DE TAL:98765432100"'
        . ' -addext "certificatePolicies=2.16.76.1.2.3.4" -keyout titular.key -outform DER -out titular.der 2>/dev/null');
    $r = $api('sign-prepare', $fields + ['certificate' => base64_encode((string) file_get_contents("$data/titular.der"))]);
    $text = noticeLines(saveResult($data, $r));
    check('sign-prepare com certificado escreve a segunda linha', $r['status'] === 200 && str_contains($text, 'Assinado por FULANO DE TAL')
        && preg_match('/Certificado e-CPF A3 \(ICP-Brasil\), emitido por AC TESTE, válido até \d\d\/\d\d\/\d{4}/u', $text) === 1, $r['status'] . ' ' . $text);
    $r = $api('sign-prepare', ['pdf' => new CURLFile($plain), 'name' => 'Fulano de Tal', 'stamp_page' => '1', 'stamp_x' => '0.3', 'stamp_y' => '0.7', 'certificate' => base64_encode((string) file_get_contents("$data/titular.der"))]);
    $text = noticeLines(saveResult($data, $r));
    check('selo no padrão: marca ICP-Brasil e tipo, quatro linhas, sem certificadora', str_contains($text, 'ICP-Brasil') && str_contains($text, 'A3') && str_contains($text, 'FULANO DE TAL')
        && preg_match('/Data: \d\d\/\d\d\/\d{4} \d\d:\d\d:\d\d-0300/', $text) === 1 && str_contains($text, 'Verifique em https://validar.iti.gov.br') && !str_contains($text, 'AC TESTE'), $text);
    $r = $api('sign-prepare', ['pdf' => new CURLFile($plain), 'name' => 'Fulano', 'stamp_page' => '1', 'stamp_x' => '0.3', 'stamp_y' => '0.7']);
    check('sem certificado o selo não diz ICP-Brasil', !str_contains(noticeLines(saveResult($data, $r)), 'ICP-Brasil'));
    exec('cd ' . escapeshellarg($data) . ' && openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/O=Gov-Br/CN=AC Final do Governo Federal do Brasil v1" -keyout gov.key -out gov.pem 2>/dev/null'
        . ' && openssl req -x509 -CA gov.pem -CAkey gov.key -newkey rsa:2048 -nodes -days 2 -subj "/CN=FULANO DE TAL:98765432100" -keyout g.key -out g.pem 2>/dev/null');
    require_once $root . '/src/PdfCertificate.php';
    $text = PdfCertificate::describe((string) file_get_contents("$data/g.pem"));
    check('certificado do gov.br não é chamado de e-CPF', $text === 'certificado gov.br', $text);
    $r = $api('sign-prepare', $fields + ['certificate' => 'bGl4bw==']);
    check('sign-prepare recusa certificado ilegível', $r['status'] === 400 && ($r['error']['error'] ?? '') === 'invalid_request', $r['body']);

    // carimbo no lugar escolhido, em página em pé e em página girada
    $two = $fixtures->pdf('carimbo', [['text' => 'Primeira'], ['rotate' => 90, 'text' => 'Girada']]);
    foreach ([1, 2] as $page) {
        $r = $api('sign-prepare', ['pdf' => new CURLFile($two), 'name' => 'FULANO DE TAL', 'stamp_page' => (string) $page, 'stamp_x' => '0.1', 'stamp_y' => '0.2']);
        $boxed = saveResult($data, $r);
        [$w, $h] = $page === 1 ? [595, 842] : [842, 595];
        preg_match('/xMin="([\d.]+)" yMin="([\d.]+)" xMax="[\d.]+" yMax="[\d.]+">Documento</', (string) shell_exec("pdftotext -f $page -l $page -bbox " . escapeshellarg($boxed) . ' -'), $at);
        check("carimbo no lugar escolhido, página {$page}, sem margem nas outras", $r['status'] === 200 && $at !== [] && abs($at[1] - (0.1 * $w + 62)) < 2 && abs($at[2] - 0.2 * $h - 5) < 6
            && substr_count(noticeLines($boxed), 'Documento assinado digitalmente') === 1 && $sizes($boxed) === $sizes($two), $r['status'] . ' ' . json_encode($at) . ' ' . substr(noticeLines($boxed), 0, 300));
    }
    $bytes = (string) file_get_contents($boxed);
    preg_match('/\/ByteRange \[0 (\d+) (\d+) (\d+)/', $bytes, $m);
    file_put_contents("$data/caixa.bin", substr($bytes, 0, (int) $m[1]) . substr($bytes, (int) $m[2]));
    exec('openssl cms -sign -binary -cades -md sha256 -outform DER -signer ' . escapeshellarg("$data/cert.pem") . ' -inkey ' . escapeshellarg("$data/chave.pem")
        . ' -in ' . escapeshellarg("$data/caixa.bin") . ' -out ' . escapeshellarg("$data/caixa.der"));
    $r = $api('sign-finish', ['pdf' => new CURLFile($boxed), 'signature' => base64_encode((string) file_get_contents("$data/caixa.der"))]);
    $boxSigned = saveResult($data, $r);
    check('assinado com carimbo passa na conferência', $r['status'] === 200 && $api('sign-verify', ['pdf' => new CURLFile($boxSigned)])['status'] === 200, (string) $r['status']);
    $merged = saveResult($data, merge($port, [$boxSigned, $plain]));
    check('ao unir, o carimbo escolhido continua na página', str_contains(noticeLines($merged), 'Documento assinado digitalmente'), noticeLines($merged));

    foreach (['página inexistente' => ['9', '0.1', '0.1'], 'fora da folha' => ['1', '2', '0.1'], 'sem número' => ['1', 'a', '0.1']] as $case => [$page, $x, $y]) {
        $r = $api('sign-prepare', ['pdf' => new CURLFile($two), 'name' => 'X', 'stamp_page' => $page, 'stamp_x' => $x, 'stamp_y' => $y]);
        check("sign-prepare recusa carimbo: {$case}", $r['status'] === 400 && ($r['error']['error'] ?? '') === 'invalid_request', $r['body']);
    }

    $r = $api('page-image', ['pdf' => new CURLFile($two), 'page' => '2']);
    $png = $r['status'] === 200 ? getimagesizefromstring($r['body']) : false;
    check('page-image devolve a página girada como ela é vista', $png !== false && $png[0] === 936 && $png[1] === 662 && ($r['headers']['x-pdf-pages'] ?? '') === '2'
        && ($r['headers']['content-type'] ?? '') === 'image/png', $r['status'] . ' ' . json_encode($png) . ' ' . json_encode($r['headers']));
    $r = $api('page-image', ['pdf' => new CURLFile($two), 'page' => '3']);
    check('page-image recusa página inexistente', $r['status'] === 400, $r['body']);

    $r = $api('sign-finish', ['pdf' => new CURLFile($signed), 'signature' => $signature]);
    check('sign-finish recusa PDF já assinado', $r['status'] === 400 && ($r['error']['error'] ?? '') === 'invalid_request', $r['body']);
    $r = $api('sign-finish', ['pdf' => new CURLFile($prepared), 'signature' => base64_encode('lixo')]);
    check('sign-finish recusa assinatura ilegível', $r['status'] === 400 && ($r['error']['error'] ?? '') === 'invalid_signature', $r['body']);
    $r = $api('sign-prepare', ['pdf' => new CURLFile($signed), 'text' => 'x', 'name' => 'x']);
    check('sign-prepare recusa PDF já assinado', $r['status'] === 400 && ($r['error']['error'] ?? '') === 'already_signed', $r['body']);

    // Formulário preenchido sem aparência: o valor não pode sumir do que vai ser assinado.
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [4 0 R] /NeedAppearances true /DR << /Font << /F1 5 0 R >> >> /DA (/F1 12 Tf 0 g) >> >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Annots [4 0 R] >>',
        '<< /Type /Annot /Subtype /Widget /FT /Tx /T (campo) /V <' . bin2hex("\xFE\xFF" . mb_convert_encoding('JOÃO CONCEIÇÃO', 'UTF-16BE', 'UTF-8')) . '> /DA (/F1 12 Tf 0 g) /Rect [72 600 400 620] /P 3 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $raw     = "%PDF-1.7\n";
    $offsets = '';

    foreach ($objects as $number => $body) {
        $offsets .= sprintf("%010d 00000 n \n", strlen($raw));
        $raw     .= ($number + 1) . " 0 obj\n$body\nendobj\n";
    }

    $size = count($objects) + 1;
    file_put_contents("$data/formulario.pdf", $raw . "xref\n0 $size\n0000000000 65535 f \n" . $offsets
        . "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n" . strlen($raw) . "\n%%EOF\n");
    $r = $api('sign-prepare', ['pdf' => new CURLFile("$data/formulario.pdf"), 'text' => 'x', 'name' => 'x']);
    check('sign-prepare mantém o valor de formulário preenchido, com acentos', $r['status'] === 200
        && str_contains(pdfText(saveResult($data, $r)), 'JOÃO CONCEIÇÃO'), $r['status'] . ' ' . substr($r['body'], 0, 200));

    echo "Reconhecimento de texto\n";
    $sentence = 'Comprovante de residencia na Rua das Laranjeiras 45';
    $page     = $fixtures->pdf('pagina-texto', [['text' => $sentence]]);
    $photo    = $data . '/pagina.jpg';
    exec('gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=jpeg -r200 -sOutputFile=' . escapeshellarg($photo) . ' ' . escapeshellarg($page));

    $scan = $data . '/escaneado-texto.pdf';
    file_put_contents($scan, $api('image-to-pdf', ['image[0]' => new CURLFile($photo)])['body']);
    $mixed = $data . '/misto.pdf';
    exec('qpdf --empty --pages ' . escapeshellarg($page) . ' ' . escapeshellarg($scan) . ' -- ' . escapeshellarg($mixed));

    $recognized = static fn (string $text): bool => str_contains($text, 'Laranjeiras');

    $r = $api('extract-text', ['pdf' => new CURLFile($photo)]);
    check('texto de uma foto', $r['status'] === 200 && ($r['error']['ocr_pages'] ?? null) === [1]
        && $recognized($r['error']['text'][0] ?? ''), substr($r['body'], 0, 300));

    $r = $api('extract-text', ['pdf' => new CURLFile($mixed)]);
    check('só a página digitalizada passa pelo OCR', ($r['error']['ocr_pages'] ?? null) === [2] && ($r['error']['pages'] ?? null) === 2
        && $recognized($r['error']['text'][0]) && $recognized($r['error']['text'][1]), substr($r['body'], 0, 300));

    $r = $api('ocr', ['pdf' => new CURLFile($mixed)]);
    check('PDF pesquisável: texto nas duas páginas', $r['status'] === 200 && ($r['headers']['x-pdf-ocr-pages'] ?? null) === '2'
        && substr_count(pdfText(saveResult($data, $r)), 'Laranjeiras') === 2, $r['status'] . ' ' . substr($r['body'], 0, 200));

    $rotated = $data . '/escaneado-girado.pdf';
    exec('qpdf --rotate=+90 ' . escapeshellarg($scan) . ' ' . escapeshellarg($rotated));
    $r = $api('ocr', ['pdf' => new CURLFile($rotated)]);
    check('página digitalizada de lado é reconhecida', $r['status'] === 200 && $recognized(pdfText(saveResult($data, $r))), $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = $api('ocr', ['pdf' => new CURLFile($page)]);
    check('PDF com texto não passa pelo OCR', $r['status'] === 200 && ($r['headers']['x-pdf-ocr-pages'] ?? null) === '', $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = $api('ocr', ['pdf' => new CURLFile($visible)]);
    $result = saveResult($data, $r);
    check('PDF assinado sai com aviso e sem campo de assinatura', ($r['headers']['x-pdf-signed-documents'] ?? null) === '0'
        && signatureFieldCount($result) === 0 && str_contains(pdfText($result), 'Assinado digitalmente no original'), $r['status'] . ' ' . substr($r['body'], 0, 200));

    $locked = $data . '/escaneado-senha.pdf';
    exec('qpdf --encrypt --user-password=abc --owner-password=xyz --bits=256 -- ' . escapeshellarg($scan) . ' ' . escapeshellarg($locked));
    $r = $api('extract-text', ['pdf' => new CURLFile($locked)]);
    check('sem a senha → password_required', $r['status'] === 422 && ($r['error']['error'] ?? '') === 'password_required', $r['body']);
    $r = $api('ocr', ['pdf' => new CURLFile($locked), 'password' => 'abc']);
    check('com a senha, sai pesquisável e sem senha', $r['status'] === 200 && $recognized(pdfText(saveResult($data, $r))), $r['status'] . ' ' . substr($r['body'], 0, 200));

    $r = $api('ocr', ['pdf' => new CURLFile($corrupt)]);
    check('ocr em PDF corrompido → 422 invalid_pdf', $r['status'] === 422 && ($r['error']['error'] ?? '') === 'invalid_pdf', $r['body']);

    $long = $data . '/quarenta-e-uma.pdf';
    exec('qpdf --empty --pages ' . str_repeat(escapeshellarg($scan) . ' ', 41) . '-- ' . escapeshellarg($long));
    $r = $api('extract-text', ['pdf' => new CURLFile($long)]);
    check('mais de 40 páginas para reconhecer → 422', $r['status'] === 422 && ($r['error']['error'] ?? '') === 'too_many_pages', substr($r['body'], 0, 300));

    $r = $api('extract-text', ['pdf' => new CURLFile($mixed), 'ocr' => '0']);
    check('ocr=0 devolve só o texto do PDF', $r['status'] === 200 && ($r['error']['ocr_pages'] ?? null) === [] && ($r['error']['pages'] ?? null) === 2
        && $recognized($r['error']['text'][0]) && ($r['error']['text'][1] ?? null) === '', substr($r['body'], 0, 300));
    $r = $api('extract-text', ['pdf' => new CURLFile($page), 'ocr' => '0', 'layout' => '0']);
    check('layout=0 na ordem de leitura', $r['status'] === 200 && ($r['error']['pages'] ?? null) === 1 && trim($r['error']['text'][0]) !== '', substr($r['body'], 0, 300));

    echo "Leitor de documentos (leitor/leitor.py)\n";
    $original = dirname($root) . '/tiroAtiro/deploy/leitor/leitor.py';

    if (is_file($original)) {
        check('cópia igual à do Tiro a Tiro, enquanto ele for o leitor em uso',
            hash_file('sha256', $original) === hash_file('sha256', $root . '/leitor/leitor.py'));
    }

    $readerTmp = $tmp . '/leitor';
    mkdir($readerTmp, 0700);

    // $socket null = pela porta, com token; senão o socket é entregue como o systemd entrega (fd 3)
    $startReader = static function (array $env, $socket = null) use ($root, $readerTmp) {
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];

        if ($socket !== null) {
            $spec[3] = $socket;
        }

        return proc_open(['python3', '-I', $root . '/leitor/leitor.py'], $spec, $p, null, $env + ['TMPDIR' => $readerTmp] + getenv());
    };

    // $body null = GET /saude; senão POST /ler com o conteúdo do arquivo
    $reader = static function (string $address, ?string $body, string $type = '', ?string $token = 'token-de-teste'): array {
        $unix = str_starts_with($address, '/');
        $ch   = curl_init('http://' . ($unix ? 'leitor' : $address) . ($body === null ? '/saude' : '/ler'));

        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => array_merge(
            $token === null ? [] : ["X-Token: {$token}"],
            $body === null ? [] : ["Content-Type: {$type}", 'Expect:']
        )] + ($unix ? [CURLOPT_UNIX_SOCKET_PATH => $address] : []) + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));

        $response = (string) curl_exec($ch);

        return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($response, true)];
    };

    $readerPort    = random_int(40001, 50000);
    $readerAddress = "127.0.0.1:{$readerPort}";
    $readerServer  = $startReader(['LEITOR_TOKEN' => 'token-de-teste', 'LEITOR_PORTA' => (string) $readerPort]);

    for ($i = 0; $i < 50 && $reader($readerAddress, null)['status'] !== 200; $i++) {
        usleep(100_000);
    }

    check('responde em /saude', $reader($readerAddress, null)['json'] === ['ok' => true]);
    check('sem token na porta → 403', $reader($readerAddress, 'x', 'application/pdf', null)['status'] === 403);
    check('tipo não aceito → 415', $reader($readerAddress, 'x', 'text/plain')['status'] === 415);

    $r = $reader($readerAddress, file_get_contents($visible), 'application/pdf');
    check('PDF assinado: texto e assinatura', $r['status'] === 200 && ($r['json']['assinatura']['assinado'] ?? null) === true
        && str_contains($r['json']['texto'] ?? '', 'ASSINATURA VISIVEL'), json_encode($r));

    $r = $reader($readerAddress, file_get_contents($scan), 'application/pdf');
    check('PDF digitalizado passa pelo OCR', $recognized($r['json']['ocr'][0]['psm3'] ?? ''), json_encode($r));

    proc_terminate($readerServer);
    proc_close($readerServer);

    $socketPath = $tmp . '/leitor.sock';
    $socket     = stream_socket_server('unix://' . $socketPath);
    $once       = $startReader(['LISTEN_FDS' => '1', 'LEITOR_TOKEN' => ''], $socket);
    $r          = $reader($socketPath, file_get_contents($photo), 'image/jpeg', null);
    check('pelo socket, sem token: lê a foto', $recognized($r['json']['ocr'][0]['psm3'] ?? ''), json_encode($r));

    for ($i = 0; $i < 50 && proc_get_status($once)['running']; $i++) {
        usleep(100_000);
    }

    check('pelo socket, atende um pedido e sai', !proc_get_status($once)['running']);
    proc_terminate($once);
    proc_close($once);
    fclose($socket);
    check('o leitor não deixa arquivo temporário', glob($readerTmp . '/*') === []);

    check('workspace limpo', glob($work . '/*') === []);
} finally {
    proc_terminate($server);
    proc_close($server);
    exec('rm -rf ' . escapeshellarg($tmp));
}

echo "\n" . ($total - $failures) . "/{$total} verificações passaram.\n";
exit($failures === 0 ? 0 : 1);

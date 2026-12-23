<?php

declare(strict_types=1);

/**
 * Casos de uso do PDF Tools, independentes de HTTP.
 *
 * Recebe uploads já normalizados (formato de um item de $_FILES) e
 * devolve o caminho do PDF resultante dentro do workspace. Usado tanto
 * pela interface quanto pela API.
 *
 * Erros previstos saem como PdfToolException; qualquer outra exceção
 * é tratada pelo chamador como erro interno.
 */
final class PdfService
{
    /**
     * Resoluções tentadas, em ordem, quando o PDF unido passa do limite
     * de tamanho. 72 dpi é o piso: abaixo disso documentos digitalizados
     * ficam ilegíveis.
     */
    private const COMPRESSION_STEPS = [150, 125, 100, 85, 72];

    /**
     * Tempo total (segundos, desde o início do merge) para as tentativas
     * de compactação. Fica abaixo do request_terminate_timeout do pool
     * (330 s), para responder com erro antes de o PHP-FPM matar o processo.
     */
    private const COMPRESSION_DEADLINE_SECONDS = 270;

    public function __construct(
        private readonly PdfProcess $process,
        private readonly PdfUpload $upload
    ) {}

    /**
     * Une vários PDFs, na ordem recebida. Imagens JPG e PNG também são
     * aceitas e entram como uma página cada (PdfImage).
     *
     * PDFs com assinatura digital entram com o aviso (PdfSignatureNotice).
     * Com $maxBytes, o resultado é compactado progressivamente até caber
     * no limite.
     *
     * @param list<array>        $files
     * @param array<int, string> $passwords Índice do arquivo => senha
     */
    public function merge(
        string $workspace,
        array $files,
        array $passwords,
        ?int $maxBytes = null,
        array $notices = []
    ): PdfResult {
        if (count($files) < 2) {
            throw new PdfToolException(
                'invalid_request',
                'É necessário enviar pelo menos dois arquivos.'
            );
        }

        return $this->assemble($workspace, $files, $passwords, $maxBytes, ['pdf', 'jpeg', 'png'], $notices);
    }

    /**
     * Converte uma ou mais imagens (JPG, PNG) num PDF, uma página por
     * imagem, na ordem recebida.
     *
     * @param list<array> $files
     */
    public function imageToPdf(string $workspace, array $files, ?int $maxBytes = null): PdfResult
    {
        if ($files === []) {
            throw new PdfToolException('invalid_request', 'Envie pelo menos uma imagem.');
        }

        return $this->assemble($workspace, $files, [], $maxBytes, ['jpeg', 'png']);
    }

    /**
     * @param list<array>        $files
     * @param array<int, string> $passwords
     * @param list<string>       $accept
     */
    private function assemble(
        string $workspace,
        array $files,
        array $passwords,
        ?int $maxBytes,
        array $accept,
        array $notices = []
    ): PdfResult {
        $startedAt = microtime(true);

        $inputFiles    = [];
        $filePasswords = [];
        $imageIndices  = [];

        foreach ($files as $index => $file) {
            try {
                $inputFile = $this->upload->save($file, $workspace, 'entrada-' . $index, $accept);

                if (!str_ends_with($inputFile, '.pdf')) {
                    $imagePdf = $workspace . '/imagem-' . $index . '.pdf';
                    PdfImage::convert($inputFile, $imagePdf);
                    @unlink($inputFile);

                    $inputFiles[]   = $imagePdf;
                    $imageIndices[] = $index;
                    continue;
                }
            } catch (PdfToolException $exception) {
                // Aponta qual arquivo da lista foi recusado.
                throw count($files) > 1
                    ? new PdfToolException(
                        $exception->errorCode,
                        $exception->getMessage(),
                        $exception->httpStatus,
                        $exception->details + ['indices' => [$index]]
                    )
                    : $exception;
            }

            $inputFiles[] = $inputFile;

            $password = $passwords[$index] ?? '';

            // Senha só para quem exige senha para abrir: num PDF só com
            // senha de proprietário, uma senha errada faria o qpdf falhar.
            if ($password !== '' && $this->process->passwordRequired($inputFile)) {
                $filePasswords[$inputFile] = $password;
            }
        }

        // Detecta arquivos que exigem senha e não receberam nenhuma.
        $missing = $this->detectMissingPasswords($inputFiles, $filePasswords);

        if ($missing !== []) {
            throw new PasswordRequiredException($missing);
        }

        // Assinaturas digitais: cada PDF assinado é trocado por uma cópia
        // (sem senha) com o aviso. O upload original não é alterado.
        $notice        = new PdfSignatureNotice($this->process);
        $signedIndices = [];

        foreach ($inputFiles as $index => $inputFile) {
            if (in_array($index, $imageIndices, true)) {
                continue;
            }

            $noticeFile = $workspace . '/aviso-' . $index . '.pdf';

            try {
                $signatures = $notice->apply(
                    $inputFile,
                    $noticeFile,
                    $filePasswords[$inputFile] ?? '',
                    trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $notices[$index] ?? '') ?? '', 0, 300))
                );
            } catch (PdfProcessException $exception) {
                throw $this->translateQpdfFailure($exception, [$index => $inputFile]);
            }

            if ($signatures > 0) {
                unset($filePasswords[$inputFile]);
                $inputFiles[$index] = $noticeFile;
                $signedIndices[]    = $index;
            }
        }

        $outputFile = $workspace . '/resultado.pdf';

        if (count($inputFiles) === 1) {
            // Uma imagem só: o PDF dela já é o resultado.
            rename($inputFiles[0], $outputFile);
        } else {
            try {
                (new PdfMerge($this->process))->merge(
                    $inputFiles,
                    $outputFile,
                    $filePasswords
                );
            } catch (PdfProcessException $exception) {
                throw $this->translateQpdfFailure($exception, $inputFiles);
            }
        }

        $compressionDpi = null;

        if ($maxBytes !== null && $this->size($outputFile) > $maxBytes) {
            [$outputFile, $compressionDpi] = $this->fitWithinLimit(
                $workspace,
                $outputFile,
                $maxBytes,
                $startedAt + self::COMPRESSION_DEADLINE_SECONDS
            );
        }

        return new PdfResult($outputFile, $signedIndices, $compressionDpi);
    }

    /**
     * Compacta com resolução cada vez menor até o arquivo caber no limite.
     *
     * @return array{0: string, 1: int} [arquivo, resolução usada]
     */
    private function fitWithinLimit(
        string $workspace,
        string $inputFile,
        int $maxBytes,
        float $deadline
    ): array {
        $compress = new PdfCompress($this->process);
        $smallest = $this->size($inputFile);
        $previous = null;

        foreach (self::COMPRESSION_STEPS as $resolution) {
            $remaining = (int) floor($deadline - microtime(true));

            if ($remaining < 5) {
                throw new PdfToolException(
                    'timeout',
                    'Não houve tempo para compactar o PDF até o tamanho máximo.',
                    504
                );
            }

            $attempt = $workspace . '/compactado-' . $resolution . '.pdf';

            $compress->compressToResolution($inputFile, $attempt, $resolution, $remaining);

            // Só a tentativa atual fica no workspace (em memória).
            if ($previous !== null) {
                @unlink($previous);
            }

            $previous = $attempt;
            $size     = $this->size($attempt);
            $smallest = min($smallest, $size);

            if ($size <= $maxBytes) {
                return [$attempt, $resolution];
            }
        }

        throw new PdfToolException(
            'size_limit_exceeded',
            sprintf(
                'Mesmo com a compactação máxima (72 dpi) o PDF ficou com %s, acima do limite de %s.',
                self::megabytes($smallest),
                self::megabytes($maxBytes)
            ),
            422,
            ['max_bytes' => $maxBytes, 'smallest_bytes' => $smallest]
        );
    }

    private function size(string $file): int
    {
        clearstatcache(true, $file);

        return (int) filesize($file);
    }

    private static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
    }

    /**
     * Compacta um único PDF. A senha só é necessária se o PDF exigir.
     * PDF assinado recebe o aviso antes de compactar.
     *
     * Com $maxBytes, o nível é ignorado: o PDF que já cabe no limite sai
     * sem compactar; o que não cabe segue a mesma escada do merge.
     */
    public function compress(
        string $workspace,
        array $file,
        string $level,
        string $password,
        ?int $maxBytes = null
    ): PdfResult {
        $startedAt = microtime(true);
        $inputFile = $this->upload->save($file, $workspace, 'entrada');
        $needsPassword = $this->process->passwordRequired($inputFile);

        if ($needsPassword && $password === '') {
            throw new PasswordRequiredException([0]);
        }

        // A cópia com o aviso já sai sem criptografia.
        $noticeFile = $this->applyNotice($workspace, $inputFile, $needsPassword ? $password : '');

        if ($noticeFile !== null) {
            $inputFile     = $noticeFile;
            $needsPassword = false;
        }

        if ($needsPassword) {
            // Descriptografa antes com o qpdf: a senha vai num arquivo de
            // argumentos, e não na linha de comando do Ghostscript.
            $decryptedFile = $workspace . '/entrada-sem-senha.pdf';

            try {
                (new PdfRemovePassword($this->process))->removePassword(
                    $inputFile,
                    $decryptedFile,
                    $password
                );
            } catch (PdfProcessException $exception) {
                throw $this->translateQpdfFailure($exception, [$inputFile]);
            }

            $inputFile = $decryptedFile;
        }

        $outputFile = $workspace . '/resultado.pdf';
        $signed     = $noticeFile !== null ? [0] : [];

        if ($maxBytes !== null) {
            if ($this->size($inputFile) <= $maxBytes) {
                rename($inputFile, $outputFile);

                return new PdfResult($outputFile, $signed);
            }

            [$outputFile, $compressionDpi] = $this->fitWithinLimit(
                $workspace,
                $inputFile,
                $maxBytes,
                $startedAt + self::COMPRESSION_DEADLINE_SECONDS
            );

            return new PdfResult($outputFile, $signed, $compressionDpi);
        }

        (new PdfCompress($this->process))->compress(
            $inputFile,
            $outputFile,
            $level
        );

        return new PdfResult($outputFile, $signed);
    }

    /**
     * Aplica o aviso de assinatura (PdfSignatureNotice) num PDF único.
     *
     * @return ?string cópia com o aviso, sem criptografia; null se o PDF
     *                 não tem assinatura digital
     */
    private function applyNotice(string $workspace, string $inputFile, string $password, string $name = 'aviso.pdf'): ?string
    {
        $noticeFile = $workspace . '/' . $name;

        try {
            $signatures = (new PdfSignatureNotice($this->process))->apply($inputFile, $noticeFile, $password);
        } catch (PdfProcessException $exception) {
            throw $this->translateQpdfFailure($exception, [$inputFile]);
        }

        return $signatures > 0 ? $noticeFile : null;
    }

    /**
     * Remove a senha de um PDF.
     */
    public function removePassword(
        string $workspace,
        array $file,
        string $password
    ): PdfResult {
        $inputFile = $this->upload->save($file, $workspace, 'entrada');

        // Se o PDF não é criptografado, não há nada a remover.
        if (!$this->process->isEncrypted($inputFile)) {
            // O qpdf também responde "não criptografado" para um arquivo
            // ilegível: confere antes de dizer que não há senha.
            try {
                $this->process->pageCount($inputFile, $workspace);
            } catch (PdfProcessException $exception) {
                throw $this->translateQpdfFailure($exception, [$inputFile]);
            }

            throw new PdfToolException(
                'no_password',
                'Este PDF não possui senha para remover.'
            );
        }

        if ($this->process->passwordRequired($inputFile)) {
            if ($password === '') {
                throw new PasswordRequiredException([0]);
            }
        } else {
            // Só senha de proprietário (restringe impressão, cópia etc.):
            // o qpdf remove sem senha, e uma senha digitada errada faria
            // a operação falhar à toa.
            $password = '';
        }

        // PDF assinado: a cópia com o aviso já sai sem a senha.
        if ($this->applyNotice($workspace, $inputFile, $password, 'resultado.pdf') !== null) {
            return new PdfResult($workspace . '/resultado.pdf', [0]);
        }

        $outputFile = $workspace . '/resultado.pdf';

        try {
            (new PdfRemovePassword($this->process))->removePassword(
                $inputFile,
                $outputFile,
                $password
            );
        } catch (PdfProcessException $exception) {
            throw $this->translateQpdfFailure($exception, [$inputFile]);
        }

        return new PdfResult($outputFile);
    }

    /**
     * Gira páginas no sentido horário (90, 180 ou 270 graus).
     *
     * $pages: "1,3-5" (numeração a partir de 1); vazio = todas. A
     * criptografia do original é mantida, salvo em PDF assinado, que
     * recebe o aviso (depois de girar, para a faixa ficar embaixo) e
     * sai sem senha, como nas demais operações.
     */
    public function rotate(
        string $workspace,
        array $file,
        string $angle,
        string $pages,
        string $password
    ): PdfResult {
        if (!in_array($angle, ['90', '180', '270'], true)) {
            throw new PdfToolException('invalid_request', 'O ângulo deve ser 90, 180 ou 270.');
        }

        $inputFile = $this->upload->save($file, $workspace, 'entrada');
        $required  = $this->process->passwordRequired($inputFile);

        if ($required && $password === '') {
            throw new PasswordRequiredException([0]);
        }

        $password     = $required ? $password : '';
        $passwordArgs = $password === '' ? [] : ['--password=' . $password];
        $rotatedFile  = $workspace . '/girado.pdf';

        try {
            $range = self::pageRange($pages, $this->process->pageCount($inputFile, $workspace, $password));

            $this->process->runQpdf(
                [$inputFile, ...$passwordArgs, '--rotate=+' . $angle . ':' . $range, $rotatedFile],
                $workspace,
                allowWarnings: true
            );
        } catch (PdfProcessException $exception) {
            throw $this->translateQpdfFailure($exception, [$inputFile]);
        }

        $outputFile = $workspace . '/resultado.pdf';

        if ($this->applyNotice($workspace, $rotatedFile, $password, 'resultado.pdf') !== null) {
            return new PdfResult($outputFile, [0]);
        }

        rename($rotatedFile, $outputFile);

        return new PdfResult($outputFile);
    }

    /**
     * Valida "1,3-5" contra o número de páginas e devolve no formato do
     * qpdf. Vazio = todas ("1-z").
     */
    private static function pageRange(string $pages, int $pageCount): string
    {
        $pages = preg_replace('/\s+/', '', $pages) ?? '';

        if ($pages === '') {
            return '1-z';
        }

        if (!preg_match('/^\d+(-\d+)?(,\d+(-\d+)?)*$/', $pages)) {
            throw new PdfToolException(
                'invalid_pages',
                'Informe as páginas como no exemplo: 1,3-5.'
            );
        }

        foreach (explode(',', $pages) as $part) {
            [$first, $last] = array_map('intval', explode('-', $part)) + [1 => null];
            $last ??= $first;

            if ($first < 1 || $last < $first || $last > $pageCount) {
                throw new PdfToolException(
                    'invalid_pages',
                    "Páginas fora do documento: {$part} (o PDF tem {$pageCount} " . ($pageCount === 1 ? 'página' : 'páginas') . ').',
                    400,
                    ['pages' => $pageCount]
                );
            }
        }

        return $pages;
    }

    /**
     * Informações de um PDF, sem gerar arquivo: tamanho, páginas,
     * criptografia e assinaturas digitais.
     *
     * Sem a senha de um PDF que exige senha para abrir, só se sabe o
     * tamanho e que ele é criptografado: o resto volta null.
     *
     * @return array<string, mixed>
     */
    public function info(string $workspace, array $file, string $password): array
    {
        $inputFile = $this->upload->save($file, $workspace, 'entrada');
        $encrypted = $this->process->isEncrypted($inputFile);
        $required  = $encrypted && $this->process->passwordRequired($inputFile);

        $info = [
            'bytes'             => $this->size($inputFile),
            'pages'             => null,
            'encrypted'         => $encrypted,
            'password_required' => $required,
            'permissions'       => null,
            'signed'            => null,
            'signatures'        => null,
        ];

        if ($required && $password === '') {
            return $info;
        }

        // Senha só faz sentido para abrir; com senha de proprietário
        // apenas, uma senha errada faria a leitura falhar à toa.
        $password = $required ? $password : '';
        $jsonFile = $workspace . '/info.json';

        try {
            $this->process->runQpdf(
                [
                    $inputFile,
                    ...($password === '' ? [] : ['--password=' . $password]),
                    '--json',
                    '--json-key=encrypt',
                    '--json-key=pages',
                    $jsonFile,
                ],
                $workspace,
                allowWarnings: true
            );

            $json = json_decode((string) file_get_contents($jsonFile), true, 512, JSON_THROW_ON_ERROR);

            $signatures = (new PdfSignatureNotice($this->process))
                ->inspect($inputFile, $workspace . '/info-objetos.json', $password);
        } catch (PdfProcessException $exception) {
            throw $this->translateQpdfFailure($exception, [$inputFile]);
        } finally {
            @unlink($jsonFile);
        }

        $capabilities = $json['encrypt']['capabilities'] ?? [];

        $info['pages']       = count($json['pages'] ?? []);
        $info['permissions'] = $encrypted
            ? [
                'print'    => (bool) ($capabilities['printhigh'] ?? false) || (bool) ($capabilities['printlow'] ?? false),
                'copy'     => (bool) ($capabilities['extract'] ?? false),
                'modify'   => (bool) ($capabilities['modifyother'] ?? false),
                'annotate' => (bool) ($capabilities['modifyannotations'] ?? false),
                'forms'    => (bool) ($capabilities['modifyforms'] ?? false),
                'assemble' => (bool) ($capabilities['modifyassembly'] ?? false),
            ]
            : null;
        $info['signed']     = $signatures !== [];
        $info['signatures'] = $signatures;

        return $info;
    }

    /**
     * Retorna os índices dos arquivos que exigem senha e não receberam nenhuma.
     *
     * @param string[]              $inputFiles
     * @param array<string, string> $passwords
     * @return int[]
     */
    private function detectMissingPasswords(array $inputFiles, array $passwords): array
    {
        $missing = [];

        foreach ($inputFiles as $index => $inputFile) {
            if (isset($passwords[$inputFile])) {
                continue;   // senha já fornecida — deixa o qpdf validar
            }

            if ($this->process->passwordRequired($inputFile)) {
                $missing[] = $index;
            }
        }

        return $missing;
    }

    /**
     * Converte a falha do qpdf num erro com código. O qpdf cita o
     * arquivo problemático na saída ("qpdf: <caminho>: invalid password"),
     * o que permite apontar qual dos arquivos falhou.
     *
     * @param array<int, string> $inputFiles Índice do arquivo => caminho
     */
    private function translateQpdfFailure(
        PdfProcessException $exception,
        array $inputFiles
    ): PdfToolException {
        $indices = [];

        foreach ($inputFiles as $index => $inputFile) {
            if (str_contains($exception->output, $inputFile . ':')) {
                $indices[] = $index;
            }
        }

        if (str_contains($exception->output, 'invalid password')) {
            return new PdfToolException(
                'invalid_password',
                count($inputFiles) > 1
                    ? 'A senha informada para os arquivos destacados está incorreta.'
                    : 'A senha informada está incorreta.',
                422,
                ['indices' => $indices]
            );
        }

        error_log('qpdf falhou: ' . $exception->getMessage());

        return new PdfToolException(
            'invalid_pdf',
            'Não foi possível processar o PDF. Verifique se o arquivo não está corrompido.',
            422,
            ['indices' => $indices]
        );
    }
}

<?php

declare(strict_types=1);

/**
 * Casos de uso do PDF Tools, independentes de HTTP.
 *
 * Recebe uploads já normalizados (formato de um item de $_FILES) e
 * devolve o caminho do PDF resultante dentro do workspace. Usado tanto
 * pela interface quanto pela API. Aqui fica só a ordem dos passos; como
 * cada passo é feito é assunto da classe dele.
 *
 * Erros previstos saem como PdfToolException; qualquer outra exceção
 * é tratada pelo chamador como erro interno.
 */
final class PdfService
{
    /** A4 a 300 dpi: foto maior é reduzida no preparar. */
    private const PHOTO_MAX_SIDE = 2480;

    public function __construct(
        private readonly PdfProcess $process,
        private readonly PdfUpload $upload,
        private readonly PdfOcr $reader
    ) {}

    /**
     * Une vários PDFs, na ordem recebida. Imagens JPG e PNG também são
     * aceitas e entram como uma página cada (PdfImage).
     *
     * PDFs com assinatura digital entram com o aviso (PdfSignatureNotice).
     * Com $maxBytes, o resultado é compactado progressivamente até caber
     * no limite. Com $pageSize "a4", as páginas saem em folhas A4 (PdfA4);
     * com "original", cada uma mantém o seu tamanho.
     *
     * @param list<array>        $files
     * @param array<int, string> $passwords Índice do arquivo => senha
     * @param array<int, string> $notices   Índice do arquivo => texto do aviso
     */
    public function merge(
        string $workspace,
        array $files,
        array $passwords,
        ?int $maxBytes = null,
        array $notices = [],
        string $pageSize = 'a4'
    ): PdfResult {
        if (!in_array($pageSize, ['a4', 'original'], true)) {
            throw new PdfToolException('invalid_request', 'O tamanho de página deve ser a4 ou original.');
        }

        if (count($files) < 2) {
            throw new PdfToolException(
                'invalid_request',
                'É necessário enviar pelo menos dois arquivos.'
            );
        }

        return $this->assemble($workspace, $files, $passwords, $maxBytes, ['pdf', 'jpeg', 'png'], $notices, $pageSize === 'a4');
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
     * Trata um arquivo recebido, para ser guardado: a imagem vira PDF (foto
     * grande é reduzida), o PDF sai sem senha, tentando as de $passwords, e
     * é conferido se abre. PDF assinado não é alterado em nada.
     *
     * @param list<string> $passwords
     */
    public function prepare(
        string $workspace,
        array $file,
        array $passwords = [],
        ?int $maxBytes = null
    ): PdfResult {
        $startedAt = microtime(true);
        $inputFile = $this->upload->save($file, $workspace, 'entrada', ['pdf', 'jpeg', 'png']);
        $signed    = false;

        if (!str_ends_with($inputFile, '.pdf')) {
            $outputFile = $this->fromImage($workspace, $inputFile, 0, self::PHOTO_MAX_SIDE);
        } elseif (PdfSignatureNotice::isSigned($inputFile)) {
            $outputFile = $inputFile;
            $signed     = true;
        } elseif ($this->translating([$inputFile], fn () => $this->process->isEncrypted($inputFile))) {
            $outputFile = $this->unlock($workspace, $inputFile, $passwords);
        } else {
            $this->translating([$inputFile], fn () => $this->process->pageCount($inputFile, $workspace));
            $outputFile = $inputFile;
        }

        $dpi = null;

        if ($maxBytes !== null) {
            if ($signed && PdfFile::size($outputFile) > $maxBytes) {
                throw new PdfToolException(
                    'size_limit_exceeded',
                    'O PDF assinado passa do limite e não pode ser compactado sem invalidar a assinatura.',
                    422
                );
            }

            [$outputFile, $dpi] = (new PdfCompress($this->process))->fitWithin($outputFile, $maxBytes, $startedAt);
        }

        return new PdfResult($outputFile, [], $dpi);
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
        $password  = $this->requireOpeningPassword($inputFile, $password);
        $signed    = [];

        // A cópia com o aviso já sai sem criptografia.
        $noticeFile = $this->applyNotice($workspace, $inputFile, $password);

        if ($noticeFile !== null) {
            $inputFile = $noticeFile;
            $signed    = [0];
        } elseif ($password !== '') {
            // Descriptografa antes com o qpdf: a senha vai num arquivo de
            // argumentos, e não na linha de comando do Ghostscript.
            $inputFile = $this->decrypt($workspace, $inputFile, $password);
        }

        $compress = new PdfCompress($this->process);

        if ($maxBytes !== null) {
            [$outputFile, $dpi] = $compress->fitWithin($inputFile, $maxBytes, $startedAt);

            return new PdfResult($outputFile, $signed, $dpi);
        }

        $outputFile = $workspace . '/resultado.pdf';
        $compress->compress($inputFile, $outputFile, $level);

        return new PdfResult($outputFile, $signed);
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
            $this->translating([$inputFile], fn () => $this->process->pageCount($inputFile, $workspace));

            throw new PdfToolException(
                'no_password',
                'Este PDF não possui senha para remover.'
            );
        }

        $password = $this->requireOpeningPassword($inputFile, $password);

        // PDF assinado: a cópia com o aviso já sai sem a senha.
        $noticeFile = $this->applyNotice($workspace, $inputFile, $password);

        if ($noticeFile !== null) {
            return new PdfResult($noticeFile, [0]);
        }

        return new PdfResult($this->decrypt($workspace, $inputFile, $password));
    }

    /**
     * Gira páginas no sentido horário (90, 180 ou 270 graus).
     *
     * $pages: "1,3-5" (numeração a partir de 1); vazio = todas. A
     * criptografia do original é mantida, salvo em PDF assinado, que
     * recebe o aviso (depois de girar, para a faixa ficar embaixo) e
     * sai sem senha, como nas demais operações.
     */
    /**
     * Primeira etapa da assinatura com a chave fora do servidor (PdfSign):
     * o texto na margem e o espaço da assinatura.
     */
    public function signPrepare(string $workspace, array $file, string $text, string $name, string $certificate = '', ?array $place = null): PdfResult
    {
        if (($place === null && trim($text) === '') || trim($name) === '') {
            throw new PdfToolException('invalid_request', 'Informe o texto da margem e o nome de quem assina.');
        }

        $inputFile  = $this->upload->save($file, $workspace, 'entrada');
        $outputFile = $workspace . '/para-assinar.pdf';

        $this->requireOpeningPassword($inputFile, '');
        $this->translating([$inputFile], fn () => (new PdfSign($this->process))->prepare($inputFile, $outputFile, $workspace, $text, $name, $certificate, $place));

        return new PdfResult($outputFile);
    }

    /** Segunda etapa: encaixa a assinatura (CMS em base64) no PDF preparado e confere. */
    public function pageImage(string $workspace, array $file, string $page): PdfResult
    {
        $inputFile  = $this->upload->save($file, $workspace, 'entrada');
        $outputFile = $workspace . '/pagina.png';

        $this->requireOpeningPassword($inputFile, '');
        $pages = $this->translating([$inputFile], fn () => (new PdfPageImage($this->process))->render($inputFile, $outputFile, (int) $page));

        return new PdfResult($outputFile, type: 'image/png', pageCount: $pages);
    }

    public function signFinish(string $workspace, array $file, string $signature): PdfResult
    {
        $inputFile  = $this->upload->save($file, $workspace, 'entrada');
        $outputFile = $workspace . '/assinado.pdf';

        (new PdfSign($this->process))->finish($inputFile, $outputFile, (string) base64_decode($signature, true));

        return new PdfResult($outputFile);
    }

    /** Confere um PDF já assinado, sem alterar nada. */
    public function signVerify(string $workspace, array $file): array
    {
        return (new PdfSign($this->process))->verify($this->upload->save($file, $workspace, 'entrada'), $workspace);
    }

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

        $inputFile   = $this->upload->save($file, $workspace, 'entrada');
        $password    = $this->requireOpeningPassword($inputFile, $password);
        $rotatedFile = $workspace . '/girado.pdf';

        $this->translating([$inputFile], function () use ($workspace, $inputFile, $password, $angle, $pages, $rotatedFile): void {
            $range = self::pageRange($pages, $this->process->pageCount($inputFile, $workspace, $password));

            $this->process->runQpdf(
                [...PdfProcess::inputArguments($inputFile, $password), '--rotate=+' . $angle . ':' . $range, $rotatedFile],
                $workspace,
                allowWarnings: true
            );
        });

        $noticeFile = $this->applyNotice($workspace, $rotatedFile, $password);

        return $noticeFile !== null
            ? new PdfResult($noticeFile, [0])
            : new PdfResult($rotatedFile);
    }

    /**
     * Separa páginas: um PDF só com as pedidas, na ordem escrita em $pages
     * ("1,3-5", a partir de 1). Sai sem senha. PDF assinado recebe o aviso
     * antes do recorte, então ele vai em todas as páginas escolhidas, mesmo
     * que a da assinatura fique de fora.
     */
    public function split(
        string $workspace,
        array $file,
        string $pages,
        string $password,
        ?int $maxBytes = null
    ): PdfResult {
        $startedAt = microtime(true);

        if (trim($pages) === '') {
            throw new PdfToolException('invalid_pages', 'Informe as páginas a separar, como no exemplo: 1,3-5.');
        }

        $inputFile = $this->upload->save($file, $workspace, 'entrada');
        $password  = $this->requireOpeningPassword($inputFile, $password);
        $range     = $this->translating(
            [$inputFile],
            fn () => self::pageRange($pages, $this->process->pageCount($inputFile, $workspace, $password))
        );

        $noticeFile = $this->applyNotice($workspace, $inputFile, $password);

        if ($noticeFile !== null) {
            $inputFile = $noticeFile;
        } elseif ($password !== '') {
            $inputFile = $this->decrypt($workspace, $inputFile, $password);
        }

        $outputFile = $workspace . '/separado.pdf';
        $this->translating(
            [$inputFile],
            fn () => (new PdfSplit($this->process))->extract($inputFile, $outputFile, $range)
        );

        $signed = $noticeFile !== null ? [0] : [];

        if ($maxBytes === null) {
            return new PdfResult($outputFile, $signed);
        }

        [$outputFile, $dpi] = (new PdfCompress($this->process))->fitWithin($outputFile, $maxBytes, $startedAt);

        return new PdfResult($outputFile, $signed, $dpi);
    }

    /**
     * PDF pesquisável: recebe PDF ou imagem e põe o texto reconhecido
     * (PdfOcr) sobre as páginas digitalizadas. Sai sem senha; PDF assinado
     * recebe o aviso, como nas demais operações que reescrevem o arquivo.
     */
    public function ocr(
        string $workspace,
        array $file,
        string $password,
        ?int $maxBytes = null
    ): PdfResult {
        $startedAt  = microtime(true);
        $inputFile  = $this->readable($workspace, $file, $password);
        $searchable = $workspace . '/pesquisavel.pdf';

        $pages = $this->translating(
            [$inputFile],
            fn () => $this->reader->makeSearchable($inputFile, $searchable, $workspace, $startedAt)
        );

        $outputFile = $pages === [] ? $inputFile : $searchable;
        $noticeFile = $this->applyNotice($workspace, $outputFile, '');
        $signed     = [];

        if ($noticeFile !== null) {
            $outputFile = $noticeFile;
            $signed     = [0];
        }

        $dpi = null;

        if ($maxBytes !== null) {
            [$outputFile, $dpi] = (new PdfCompress($this->process))->fitWithin($outputFile, $maxBytes, $startedAt);
        }

        return new PdfResult($outputFile, $signed, $dpi, $pages);
    }

    /**
     * Texto de cada página de um PDF ou imagem, sem gerar arquivo.
     *
     * @return array{pages: int, ocr_pages: list<int>, text: list<string>}
     */
    public function extractText(string $workspace, array $file, string $password, bool $ocr = true, bool $layout = true): array
    {
        $startedAt = microtime(true);
        $inputFile = $this->readable($workspace, $file, $password);

        return $this->translating(
            [$inputFile],
            fn () => $this->reader->extract($inputFile, $workspace, $startedAt, $ocr, $layout)
        );
    }

    /**
     * Informações de um PDF, sem gerar arquivo (PdfInspector).
     *
     * @return array<string, mixed>
     */
    public function info(string $workspace, array $file, string $password): array
    {
        $inputFile = $this->upload->save($file, $workspace, 'entrada');

        return $this->translating(
            [$inputFile],
            fn () => (new PdfInspector($this->process))->inspect($inputFile, $password)
        );
    }

    /* ------------------------------------------------------------
     * Passos comuns às operações
     * ---------------------------------------------------------- */

    /**
     * Junta os arquivos num PDF: converte as imagens, abre os protegidos,
     * troca os assinados pela cópia com aviso e respeita o limite.
     *
     * @param list<array>        $files
     * @param array<int, string> $passwords
     * @param list<string>       $accept
     * @param array<int, string> $notices
     */
    private function assemble(
        string $workspace,
        array $files,
        array $passwords,
        ?int $maxBytes,
        array $accept,
        array $notices = [],
        bool $a4 = false
    ): PdfResult {
        $startedAt  = microtime(true);
        $inputFiles = [];
        $images     = [];

        foreach ($files as $index => $file) {
            try {
                $inputFile = $this->upload->save($file, $workspace, 'entrada-' . $index, $accept);

                if (!str_ends_with($inputFile, '.pdf')) {
                    $inputFile      = $this->fromImage($workspace, $inputFile, $index);
                    $images[$index] = true;
                }
            } catch (PdfToolException $exception) {
                // Aponta qual arquivo da lista foi recusado.
                throw count($files) > 1 ? $exception->withIndices([$index]) : $exception;
            }

            $inputFiles[$index] = $inputFile;
        }

        // Senha de cada PDF; todos os que faltam são apontados de uma vez.
        $opening = [];
        $missing = [];

        foreach (array_diff_key($inputFiles, $images) as $index => $inputFile) {
            $password = $this->process->openingPassword($inputFile, $passwords[$index] ?? '');

            if ($password === null) {
                $missing[] = $index;
            } else {
                $opening[$index] = $password;
            }
        }

        if ($missing !== []) {
            throw new PasswordRequiredException($missing);
        }

        // Assinaturas digitais: cada PDF assinado é trocado por uma cópia
        // (sem senha) com o aviso. O upload original não é alterado.
        $signed = [];

        foreach ($opening as $index => $password) {
            $noticeFile = $this->applyNotice($workspace, $inputFiles[$index], $password, $notices[$index] ?? '', $index, $a4);

            if ($noticeFile !== null) {
                $inputFiles[$index] = $noticeFile;
                $opening[$index]    = '';
                $signed[]           = $index;
            }
        }

        if (count($inputFiles) === 1) {
            // Uma imagem só: o PDF dela já é o resultado.
            $outputFile = $inputFiles[0];
        } else {
            $filePasswords = [];

            foreach ($opening as $index => $password) {
                $filePasswords[$inputFiles[$index]] = $password;
            }

            $outputFile = $workspace . '/resultado.pdf';

            $this->translating($inputFiles, fn () => (new PdfMerge($this->process))->merge(
                $inputFiles,
                $outputFile,
                $filePasswords
            ));
        }

        // Antes da compactação: o limite vale para o que sai.
        if ($a4) {
            $sheetsFile = $workspace . '/a4.pdf';
            $fitted     = $this->translating(
                [$outputFile],
                fn () => (new PdfA4($this->process))->fit($outputFile, $sheetsFile)
            );

            $outputFile = $fitted ? $sheetsFile : $outputFile;
        }

        $dpi = null;

        if ($maxBytes !== null) {
            [$outputFile, $dpi] = (new PdfCompress($this->process))->fitWithin($outputFile, $maxBytes, $startedAt);
        }

        return new PdfResult($outputFile, $signed, $dpi);
    }

    /**
     * Salva um PDF ou imagem como PDF legível pelas ferramentas de texto:
     * imagem vira uma página, e o protegido sai sem criptografia.
     */
    private function readable(string $workspace, array $file, string $password): string
    {
        $inputFile = $this->upload->save($file, $workspace, 'entrada', ['pdf', 'jpeg', 'png']);

        if (!str_ends_with($inputFile, '.pdf')) {
            return $this->fromImage($workspace, $inputFile, 0);
        }

        $password = $this->requireOpeningPassword($inputFile, $password);

        if ($this->process->isEncrypted($inputFile)) {
            return $this->decrypt($workspace, $inputFile, $password);
        }

        // Arquivo ilegível é recusado aqui, com invalid_pdf.
        $this->translating([$inputFile], fn () => $this->process->pageCount($inputFile, $workspace));

        return $inputFile;
    }

    /**
     * Cópia sem criptografia, tentando cada senha quando o PDF exige uma.
     *
     * @param list<string> $passwords
     */
    private function unlock(string $workspace, string $inputFile, array $passwords): string
    {
        $candidates = $this->process->passwordRequired($inputFile)
            ? array_filter($passwords, static fn (string $password) => $password !== '')
            : [''];

        foreach ($candidates as $password) {
            try {
                return $this->decrypt($workspace, $inputFile, $password);
            } catch (PdfToolException $exception) {
                if ($exception->errorCode !== 'invalid_password') {
                    throw $exception;
                }
            }
        }

        throw new PasswordRequiredException([0]);
    }

    /** Troca a imagem salva por um PDF de uma página. */
    private function fromImage(string $workspace, string $imageFile, int $index, ?int $maxSide = null): string
    {
        $pdfFile = $workspace . '/imagem-' . $index . '.pdf';

        PdfImage::convert($imageFile, $pdfFile, $maxSide);
        @unlink($imageFile);

        return $pdfFile;
    }

    /** Senha que abre o PDF; sem ela, password_required. */
    private function requireOpeningPassword(string $inputFile, string $password): string
    {
        return $this->process->openingPassword($inputFile, $password)
            ?? throw new PasswordRequiredException([0]);
    }

    /**
     * Aplica o aviso de assinatura (PdfSignatureNotice) num PDF.
     *
     * @return ?string cópia com o aviso, sem criptografia; null se o PDF
     *                 não tem assinatura digital
     */
    private function applyNotice(
        string $workspace,
        string $inputFile,
        string $password,
        string $text = '',
        int $index = 0,
        bool $forA4 = false
    ): ?string {
        $noticeFile = $workspace . '/aviso-' . $index . '.pdf';

        $signatures = $this->translating(
            [$index => $inputFile],
            fn () => (new PdfSignatureNotice($this->process))->apply($inputFile, $noticeFile, $password, $text, $forA4)
        );

        return $signatures > 0 ? $noticeFile : null;
    }

    /** Cópia sem criptografia. */
    private function decrypt(string $workspace, string $inputFile, string $password): string
    {
        $outputFile = $workspace . '/sem-senha.pdf';

        $this->translating(
            [$inputFile],
            fn () => (new PdfRemovePassword($this->process))->removePassword($inputFile, $outputFile, $password)
        );

        return $outputFile;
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
     * Executa um passo sobre os arquivos dados, convertendo a falha do
     * qpdf num erro com código.
     *
     * @param array<int, string> $inputFiles Índice do arquivo => caminho
     */
    private function translating(array $inputFiles, callable $step): mixed
    {
        try {
            return $step();
        } catch (PdfProcessException $exception) {
            throw $this->translateQpdfFailure($exception, $inputFiles);
        }
    }

    /**
     * O qpdf cita o arquivo problemático na saída ("qpdf: <caminho>:
     * invalid password"), o que permite apontar qual dos arquivos falhou.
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

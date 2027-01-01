<?php

declare(strict_types=1);

/**
 * Assinar um PDF avulso com o token (public/assinatura.php). A tela abre o pedido,
 * mostra as páginas e guarda o lugar do carimbo; o programa do computador
 * (deploy/assinatura-a3/assinar.py), com o bilhete no cabeçalho X-Assinatura-Token,
 * busca o PDF, pede o preparado e devolve a assinatura. O programa não tem chave da
 * API: o bilhete só vale para aquele PDF. A chave e o PIN não passam por aqui.
 */
final class PdfSignDesk
{
    public static function handle(): void
    {
        $token = $_SERVER['HTTP_X_ASSINATURA_TOKEN'] ?? null;

        try {
            $config = require __DIR__ . '/../config/config.php';
            $desk   = new self(
                new PdfSignTicket($config['storage']['temporary_path'] . '-bilhetes'),
                require __DIR__ . '/application.php'
            );

            $token === null ? $desk->screen() : $desk->program((string) $token);
        } catch (Throwable $exception) {
            if (!$exception instanceof PdfToolException) {
                error_log('PDF Tools — assinatura avulsa: ' . $exception);
                $exception = new PdfToolException('internal_error', 'Falha no servidor. Tente de novo.', 500);
            }

            // O programa lê a mensagem no campo "erro", como no Tiro a Tiro.
            $token === null
                ? PdfResponse::error($exception)
                : PdfResponse::json($exception->httpStatus, ['erro' => $exception->getMessage()]);
        }
    }

    /** @param array{application: PdfApplication, process: PdfProcess} $app */
    private function __construct(
        private readonly PdfSignTicket $tickets,
        private readonly array $app
    ) {}

    /** Ações da tela, todas por POST. */
    private function screen(): void
    {
        PdfController::assertMethod('POST');
        PdfRequest::assertBodyReceived();
        $action = PdfRequest::string('acao');

        if ($action === 'abrir') {
            $this->open();

            return;
        }

        $token = PdfRequest::string('bilhete');

        if ($action === 'cancelar') {
            $this->tickets->delete($this->tickets->open($token));
            PdfResponse::json(200, ['ok' => true]);

            return;
        }

        $directory = $this->tickets->open($token);
        $data      = $this->tickets->read($directory);

        match ($action) {
            'pagina'   => $this->page($directory),
            'lugar'    => $this->place($directory, $data),
            'situacao' => PdfResponse::json(200, ['assinado_por' => $data['assinado_por'] ?? null]),
            'baixar'   => $this->download($directory, $data),
            default    => throw new PdfToolException('invalid_operation', 'Operação inválida.'),
        };
    }

    private function program(string $token): void
    {
        $directory = $this->tickets->open($token);
        $data      = $this->tickets->read($directory);

        if (isset($data['assinado_por'])) {
            throw new PdfToolException('expired', 'Este pedido já foi assinado.', 404);
        }

        $action = (string) ($_GET['acao'] ?? '');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            match ($action) {
                'dados' => PdfResponse::json(200, ['avulso' => true, 'arquivo' => $data['arquivo'] ?? '']),
                'pdf'   => PdfResponse::pdf(new PdfResult($directory . '/entrada.pdf')),
                default => throw new PdfToolException('invalid_operation', 'Operação inválida.'),
            };

            return;
        }

        $body = (string) file_get_contents('php://input', false, null, 0, 2 * PdfSign::RESERVED);

        match ($action) {
            'preparar' => $this->prepare($directory, $data, (array) json_decode($body, true)),
            'fechar'   => $this->finish($directory, $data, $body),
            default    => throw new PdfToolException('invalid_operation', 'Operação inválida.'),
        };
    }

    private function open(): void
    {
        $file = PdfRequest::singleUpload('pdf');

        $this->work(function (string $workspace) use ($file): array {
            $input = (new PdfUpload())->save($file, $workspace, 'entrada');

            if (PdfSignatureNotice::isSigned($input)) {
                throw new PdfToolException('already_signed', 'O PDF já tem assinatura, e assinar de novo a invalidaria.');
            }

            // Conta as páginas e já prova que o PDF abre sem senha.
            $pages = $this->renderPage($input, $workspace . '/pagina.png', 1);
            [$token, $directory] = $this->tickets->create();

            $name = preg_replace('/[\x00-\x1F\x7F\/\\\\"]+/', ' ', basename((string) ($file['name'] ?? ''))) ?? '';
            copy($input, $directory . '/entrada.pdf');
            $this->tickets->write($directory, ['arquivo' => mb_substr(mb_check_encoding($name, 'UTF-8') ? $name : 'documento.pdf', 0, 120)]);

            return ['bilhete' => $token, 'paginas' => $pages];
        });
    }

    private function page(string $directory): void
    {
        $page = (int) PdfRequest::string('pagina', '1');

        $this->work(function (string $workspace) use ($directory, $page): PdfResult {
            $output = $workspace . '/pagina.png';
            $pages  = $this->renderPage($directory . '/entrada.pdf', $output, $page);

            return new PdfResult($output, type: 'image/png', pageCount: $pages);
        });
    }

    /** @param array<string, mixed> $data */
    private function place(string $directory, array $data): void
    {
        $place = PdfRequest::stampPlace() ?? throw new PdfToolException('invalid_request', 'Escolha o lugar do carimbo.');

        $this->tickets->write($directory, ['lugar' => $place] + $data);
        PdfResponse::json(200, ['ok' => true]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $request {"nome", "certificado"} do programa
     */
    private function prepare(string $directory, array $data, array $request): void
    {
        $name = is_string($request['nome'] ?? null) ? trim(mb_substr(explode(':', $request['nome'])[0], 0, 120)) : '';

        if ($name === '' || !isset($data['lugar'])) {
            throw new PdfToolException('invalid_request', 'Falta o nome de quem assina ou o lugar do carimbo.');
        }

        $certificate = is_string($request['certificado'] ?? null) ? $request['certificado'] : '';

        $this->work(function (string $workspace) use ($directory, $data, $name, $certificate): PdfResult {
            $output = $workspace . '/para-assinar.pdf';

            try {
                (new PdfSign($this->app['process']))->prepare($directory . '/entrada.pdf', $output, $workspace, '', $name, $certificate, $data['lugar']);
            } catch (PdfProcessException) {
                throw new PdfToolException('invalid_pdf', 'Não consegui preparar este PDF para assinar.');
            }

            copy($output, $directory . '/preparado.pdf');
            $this->tickets->write($directory, $data);

            return new PdfResult($output);
        });
    }

    /** @param array<string, mixed> $data */
    private function finish(string $directory, array $data, string $signature): void
    {
        $this->work(function (string $workspace) use ($directory, $data, $signature): array {
            $sign   = new PdfSign($this->app['process']);
            $output = $workspace . '/assinado.pdf';

            $sign->finish($directory . '/preparado.pdf', $output, $signature);
            $signer = $sign->verify($output, $workspace)['signer'] ?: 'signatário sem nome';

            copy($output, $directory . '/assinado.pdf');
            @unlink($directory . '/entrada.pdf');
            @unlink($directory . '/preparado.pdf');
            $this->tickets->write($directory, ['assinado_por' => $signer] + $data);

            return ['assinado_por' => $signer, 'mensagem' => "Pronto: assinado por {$signer}. Baixe o arquivo na tela do PDF Tools."];
        });
    }

    /** @param array<string, mixed> $data */
    private function download(string $directory, array $data): void
    {
        if (!isset($data['assinado_por'])) {
            throw new PdfToolException('invalid_request', 'O PDF ainda não foi assinado.');
        }

        $base = preg_replace('/\.pdf$/i', '', (string) ($data['arquivo'] ?? '')) ?: 'documento';

        PdfResponse::pdf(new PdfResult($directory . '/assinado.pdf'), $base . '-assinado.pdf');
        $this->tickets->delete($directory);
    }

    private function renderPage(string $input, string $output, int $page): int
    {
        try {
            return (new PdfPageImage($this->app['process']))->render($input, $output, $page);
        } catch (PdfProcessException) {
            throw new PdfToolException('invalid_pdf', 'Não consegui abrir o PDF. Se ele tem senha, use antes "Remover senha".');
        }
    }

    /** Roda um passo num workspace descartável e envia o resultado. */
    private function work(Closure $step): void
    {
        $this->app['application']->run(
            $step,
            static fn (PdfResult|array $result) => $result instanceof PdfResult
                ? PdfResponse::pdf($result)
                : PdfResponse::json(200, $result)
        );
    }
}

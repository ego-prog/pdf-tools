<?php

declare(strict_types=1);

/**
 * Execução das operações via HTTP, comum à interface e à API.
 */
final class PdfController
{
    /**
     * Executa a ação e converte qualquer exceção em resposta JSON.
     */
    public static function respond(callable $action): void
    {
        try {
            $action();
        } catch (PdfToolException $exception) {
            PdfResponse::error($exception);
        } catch (Throwable $exception) {
            PdfResponse::internalError($exception);
        }
    }

    public static function has(string $operation): bool
    {
        return isset(self::operations()[$operation]);
    }

    /**
     * Processa uma operação a partir de $_POST/$_FILES e envia o resultado.
     */
    public static function process(string $operation): void
    {
        $handler = self::operations()[$operation] ?? throw new PdfToolException(
            'invalid_operation',
            'Operação inválida.'
        );

        // Dentro do respond(): falha de configuração (binário ausente,
        // diretório sem permissão) também vira resposta JSON.
        $app = require __DIR__ . '/application.php';

        PdfRequest::assertBodyReceived();

        $app['application']->run(
            static fn (string $workspace): PdfResult|array => $handler($app['service'], $workspace),
            static fn (PdfResult|array $result) => $result instanceof PdfResult
                ? PdfResponse::pdf($result)
                : PdfResponse::json(200, $result)
        );
    }

    /**
     * Todas as operações e os campos que cada uma lê. É a única lista:
     * a interface as chama pelo nome e a API, pelo nome com hífens.
     *
     * @return array<string, Closure(PdfService, string): (PdfResult|array)>
     */
    private static function operations(): array
    {
        return [
            'merge' => static fn (PdfService $service, string $workspace) => $service->merge(
                $workspace,
                PdfRequest::uploads('pdf'),
                PdfRequest::stringList('password', 'pdf'),
                PdfRequest::maxBytes('max_bytes'),
                PdfRequest::stringList('notice', 'pdf'),
                PdfRequest::string('page_size', 'a4')
            ),
            'image_to_pdf' => static fn (PdfService $service, string $workspace) => $service->imageToPdf(
                $workspace,
                PdfRequest::uploads('image'),
                PdfRequest::maxBytes('max_bytes')
            ),
            'prepare' => static fn (PdfService $service, string $workspace) => $service->prepare(
                $workspace,
                PdfRequest::singleUpload('file'),
                PdfRequest::strings('password', 20),
                PdfRequest::maxBytes('max_bytes')
            ),
            'compress' => static fn (PdfService $service, string $workspace) => $service->compress(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('level', 'media'),
                PdfRequest::string('password'),
                PdfRequest::maxBytes('max_bytes')
            ),
            'remove_password' => static fn (PdfService $service, string $workspace) => $service->removePassword(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('password')
            ),
            'sign_prepare' => static fn (PdfService $service, string $workspace) => $service->signPrepare(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('text'),
                PdfRequest::string('name'),
                PdfRequest::string('certificate'),
                PdfRequest::stampPlace()
            ),
            'page_image' => static fn (PdfService $service, string $workspace) => $service->pageImage(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('page', '1')
            ),
            'sign_finish' => static fn (PdfService $service, string $workspace) => $service->signFinish(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('signature')
            ),
            'sign_verify' => static fn (PdfService $service, string $workspace) => $service->signVerify(
                $workspace,
                PdfRequest::singleUpload('pdf')
            ),
            'rotate' => static fn (PdfService $service, string $workspace) => $service->rotate(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('angle'),
                PdfRequest::string('pages'),
                PdfRequest::string('password')
            ),
            'split' => static fn (PdfService $service, string $workspace) => $service->split(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('pages'),
                PdfRequest::string('password'),
                PdfRequest::maxBytes('max_bytes')
            ),
            'ocr' => static fn (PdfService $service, string $workspace) => $service->ocr(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('password'),
                PdfRequest::maxBytes('max_bytes')
            ),
            'extract_text' => static fn (PdfService $service, string $workspace) => $service->extractText(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('password'),
                PdfRequest::string('ocr', '1') !== '0',
                PdfRequest::string('layout', '1') !== '0'
            ),
            'info' => static fn (PdfService $service, string $workspace) => $service->info(
                $workspace,
                PdfRequest::singleUpload('pdf'),
                PdfRequest::string('password')
            ),
        ];
    }

    public static function assertMethod(string $method): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== $method) {
            throw new PdfToolException(
                'method_not_allowed',
                'Método não permitido.',
                405
            );
        }
    }
}

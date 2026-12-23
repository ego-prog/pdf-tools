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

    /**
     * Processa uma operação a partir de $_POST/$_FILES e envia o PDF.
     *
     * @param string $operation merge | image_to_pdf | compress | remove_password | rotate | info
     */
    public static function process(string $operation): void
    {
        if (!in_array($operation, ['merge', 'image_to_pdf', 'compress', 'remove_password', 'rotate', 'info'], true)) {
            throw new PdfToolException(
                'invalid_operation',
                'Operação inválida.'
            );
        }

        // Dentro do respond(): falha de configuração (binário ausente,
        // diretório sem permissão) também vira resposta JSON.
        $app = require __DIR__ . '/application.php';

        PdfRequest::assertBodyReceived();

        $service = new PdfService($app['process'], new PdfUpload());

        if ($operation === 'info') {
            // Responde JSON; o workspace é apagado mesmo em caso de erro.
            $workspace = $app['workspace'];

            try {
                $info = $service->info(
                    $workspace->create(),
                    PdfRequest::singleUpload('pdf'),
                    PdfRequest::string('password')
                );
            } finally {
                $workspace->cleanup();
            }

            PdfResponse::json(200, $info);

            return;
        }

        $app['application']->run(
            fn (string $path): PdfResult => match ($operation) {
                'merge' => $service->merge(
                    $path,
                    PdfRequest::uploads('pdf'),
                    PdfRequest::stringList('password', 'pdf'),
                    PdfRequest::maxBytes('max_bytes'),
                    PdfRequest::stringList('notice', 'pdf')
                ),
                'image_to_pdf' => $service->imageToPdf(
                    $path,
                    PdfRequest::uploads('image'),
                    PdfRequest::maxBytes('max_bytes')
                ),
                'compress' => $service->compress(
                    $path,
                    PdfRequest::singleUpload('pdf'),
                    PdfRequest::string('level', 'media'),
                    PdfRequest::string('password'),
                    PdfRequest::maxBytes('max_bytes')
                ),
                'rotate' => $service->rotate(
                    $path,
                    PdfRequest::singleUpload('pdf'),
                    PdfRequest::string('angle'),
                    PdfRequest::string('pages'),
                    PdfRequest::string('password')
                ),
                'remove_password' => $service->removePassword(
                    $path,
                    PdfRequest::singleUpload('pdf'),
                    PdfRequest::string('password')
                ),
            },
            fn (PdfResult $result) => PdfResponse::pdf($result)
        );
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

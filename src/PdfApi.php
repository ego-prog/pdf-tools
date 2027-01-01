<?php

declare(strict_types=1);

/**
 * API v1 — mesmas operações da interface, autenticadas por chave.
 *
 * POST /api/v1/merge
 * POST /api/v1/image-to-pdf
 * POST /api/v1/prepare
 * POST /api/v1/compress
 * POST /api/v1/remove-password
 * POST /api/v1/rotate
 * POST /api/v1/split
 * POST /api/v1/ocr
 * POST /api/v1/extract-text
 * POST /api/v1/info
 * POST /api/v1/page-image
 * POST /api/v1/sign-prepare
 * POST /api/v1/sign-finish
 * POST /api/v1/sign-verify
 * GET  /api/v1/health
 *
 * Documentação: docs/API.md
 */
final class PdfApi
{
    private const PREFIX = '/api/v1/';

    public static function handle(string $path): void
    {
        PdfController::respond(static function () use ($path): void {
            $config = require __DIR__ . '/../config/config.php';

            // Autentica antes de rotear: sem chave, nenhuma rota é revelada.
            $client = (new PdfApiKeys($config['api']['keys_file']))
                ->authenticate();

            $route = str_starts_with($path, self::PREFIX)
                ? trim(substr($path, strlen(self::PREFIX)), '/')
                : '';

            if ($route === 'health') {
                PdfController::assertMethod('GET');

                PdfResponse::json(200, [
                    'status' => 'ok',
                    'client' => $client,
                ]);

                return;
            }

            // Rota = nome da operação com hífens (image-to-pdf).
            $operation = str_replace('-', '_', $route);

            if (str_contains($route, '_') || !PdfController::has($operation)) {
                throw new PdfToolException(
                    'not_found',
                    'Rota não encontrada.',
                    404
                );
            }

            PdfController::assertMethod('POST');
            PdfController::process($operation);
        });
    }
}

<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

/* ============================================================
 * API — /api/v1/* (autenticada por chave)
 * ============================================================ */
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (str_starts_with($requestPath, '/api/')) {
    PdfApi::handle($requestPath);
    exit;
}

// Assinar PDF avulso: a tela e o programa do computador. Sem ".php" no endereço, porque o
// site do Tiro a Tiro atenderia ele mesmo, antes do proxy /pdf-tools/.
if ($requestPath === '/assinatura') {
    PdfSignDesk::handle();
    exit;
}

/* ============================================================
 * GET — a tela (views/screen.php)
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    require __DIR__ . '/../views/screen.php';
    exit;
}

/* ============================================================
 * POST — processamento pela interface
 *
 * Toda resposta de erro é JSON: {"error": "<código>", "message": ...}.
 * ============================================================ */
PdfController::respond(static function (): void {
    PdfController::assertMethod('POST');
    PdfController::process(PdfRequest::string('operation'));
});

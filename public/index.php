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
 * GET — renderiza a interface
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
?>
    <!DOCTYPE html>
    <html lang="pt-BR">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>PDF Tools</title>

        <link rel="stylesheet" href="css/app.css?v=<?= filemtime(__DIR__ . '/css/app.css') ?>">
    </head>

    <body>

        <main class="container">
            <h1>PDF Tools</h1>
            <p class="subtitle">Ferramentas locais e temporárias para PDFs.</p>

            <section class="panel">

                <div class="tools">
                    <button
                        type="button"
                        class="tool-button active"
                        data-operation="merge">
                        Unir PDFs
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="image_to_pdf">
                        Imagem para PDF
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="compress">
                        Compactar PDF
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="remove_password">
                        Remover senha
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="rotate">
                        Girar páginas
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="split">
                        Separar páginas
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="ocr">
                        PDF pesquisável
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="extract_text">
                        Extrair texto
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="info">
                        Informações
                    </button>

                    <button
                        type="button"
                        class="tool-button"
                        data-operation="sign">
                        Assinar com meu token
                    </button>
                </div>

                <label class="dropzone" id="dropzone">
                    <input
                        type="file"
                        id="fileInput"
                        accept="application/pdf,.pdf"
                        multiple>

                    <strong id="dropzoneTitle">Selecione os arquivos PDF</strong>
                    <span id="dropzoneText">
                        Clique aqui ou arraste os arquivos para esta área.
                    </span>
                </label>

                <div
                    class="compression-options"
                    id="compressionOptions"
                    hidden>

                    <label for="compressionLevel">
                        Nível de compactação
                    </label>

                    <select id="compressionLevel">
                        <option value="baixa">Baixa</option>
                        <option value="media" selected>Média</option>
                        <option value="alta">Alta</option>
                    </select>

                </div>

                <div
                    class="rotate-options"
                    id="rotateOptions"
                    hidden>

                    <label for="rotateAngle">
                        Girar
                    </label>

                    <select id="rotateAngle">
                        <option value="90" selected>90° no sentido horário</option>
                        <option value="270">90° no sentido anti-horário</option>
                        <option value="180">180° (de cabeça para baixo)</option>
                    </select>

                    <label for="rotatePages">
                        Páginas (opcional)
                    </label>

                    <input
                        type="text"
                        id="rotatePages"
                        inputmode="numeric"
                        placeholder="Todas — ou, por exemplo, 1,3-5">

                </div>

                <div
                    class="split-options"
                    id="splitOptions"
                    hidden>

                    <label for="splitPages">
                        Páginas a separar
                    </label>

                    <input
                        type="text"
                        id="splitPages"
                        inputmode="numeric"
                        placeholder="Por exemplo, 1,3-5">

                    <small>
                        O novo PDF leva só essas páginas, na ordem escrita.
                        Para separar outro documento do mesmo arquivo, troque
                        as páginas e envie de novo.
                    </small>

                </div>

                <div
                    class="merge-options"
                    id="mergeOptions">

                    <label>
                        <input type="checkbox" id="pageA4" checked>
                        Padronizar as páginas em A4
                    </label>

                    <small>
                        Páginas maiores são reduzidas para caber; as menores
                        ficam no tamanho original, centralizadas na folha.
                    </small>

                </div>

                <div
                    class="size-options"
                    id="sizeOptions">

                    <label for="maxSize">
                        Tamanho máximo do arquivo final (MB, opcional)
                    </label>

                    <input
                        type="number"
                        id="maxSize"
                        min="0.1"
                        step="0.1"
                        inputmode="decimal"
                        placeholder="Sem limite">

                    <small>
                        Se o PDF final passar desse tamanho, ele é compactado
                        aos poucos até caber (no mínimo 72 dpi). Ao compactar,
                        o limite substitui o nível; um PDF que já cabe não
                        é compactado.
                    </small>

                </div>

                <div
                    class="single-password-options"
                    id="singlePasswordOptions"
                    hidden>

                    <label for="singlePassword">
                        Senha do PDF (se houver)
                    </label>

                    <input
                        type="password"
                        id="singlePassword"
                        placeholder="Senha">

                </div>

                <div class="file-list" id="fileList">
                    <div class="empty">
                        Nenhum arquivo selecionado.
                    </div>
                </div>

                <div class="actions">

                    <button
                        type="button"
                        class="primary"
                        id="mergeButton"
                        disabled>
                        Unir PDFs
                    </button>

                    <button
                        type="button"
                        class="secondary"
                        id="clearButton">
                        Limpar
                    </button>

                </div>

                <div id="message" class="message"></div>

                <div id="signArea" class="sign-area" hidden>
                    <p class="sign-help">Clique na página ou arraste o retângulo até onde o carimbo deve ficar.</p>
                    <div class="sign-nav">
                        <button type="button" class="secondary" id="signPrevious" aria-label="Página anterior">‹</button>
                        <span id="signPage"></span>
                        <button type="button" class="secondary" id="signNext" aria-label="Próxima página">›</button>
                    </div>
                    <div class="sign-sheet" id="signSheet">
                        <img id="signImage" alt="Página do documento" draggable="false">
                        <div class="sign-box" id="signBox" hidden>Carimbo da assinatura</div>
                    </div>
                    <div class="actions">
                        <button type="button" class="primary" id="signHere" disabled>Assinar aqui</button>
                        <button type="button" class="primary" id="signDownload" hidden>Baixar PDF assinado</button>
                    </div>
                </div>

                <dl id="infoResult" class="info-result" hidden></dl>

                <div id="textResult" class="text-result" hidden>
                    <textarea id="textContent" rows="18" readonly aria-label="Texto reconhecido"></textarea>
                    <button type="button" class="secondary" id="copyText">Copiar texto</button>
                </div>

            </section>
        </main>

        <script src="js/assinar.js?v=<?= filemtime(__DIR__ . '/js/assinar.js') ?>"></script>
        <script src="js/app.js?v=<?= filemtime(__DIR__ . '/js/app.js') ?>"></script>

    </body>

    </html>
<?php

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

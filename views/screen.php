<?php

declare(strict_types=1);

// A tela do PDF Tools. A data do arquivo no endereço faz o navegador buscar a versão nova.
$asset = static fn (string $path): string => $path . '?v=' . filemtime(__DIR__ . '/../public/' . $path);
?>
<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PDF Tools</title>

    <link rel="stylesheet" href="<?= $asset('css/app.css') ?>">
</head>

<body>

    <main class="container">
        <header class="masthead">
            <h1>PDF Tools</h1>
            <p class="subtitle">Nada fica guardado: os arquivos são apagados depois de cada operação.</p>
        </header>

        <section class="panel">

            <!-- Botões (computador) e lista (celular) vêm da tabela TOOLS (js/tools.js). -->
            <nav class="tools" id="tools" aria-label="Ferramentas"></nav>
            <label class="tool-select">
                <span>Ferramenta</span>
                <select id="toolSelect"></select>
            </label>

            <div class="tool-head">
                <h2 id="toolTitle"></h2>
                <p id="toolDescription"></p>
            </div>

            <label class="dropzone" id="dropzone">
                <input
                    type="file"
                    id="fileInput"
                    accept="application/pdf,.pdf"
                    multiple>

                <strong id="dropzoneTitle">Escolher arquivos</strong>
                <span id="dropzoneText">ou arraste para cá</span>
            </label>

            <p class="list-help" id="listHelp" hidden>A ordem da lista é a ordem das páginas. Arraste ou use as setas.</p>
            <ol class="file-list" id="fileList" aria-label="Arquivos escolhidos"></ol>

            <div id="settings" hidden>

                <div class="options" id="compressionOptions" hidden>
                    <label for="compressionLevel">Nível de compactação</label>
                    <select id="compressionLevel">
                        <option value="baixa">Baixa: melhor qualidade</option>
                        <option value="media" selected>Média: recomendada</option>
                        <option value="alta">Alta: menor arquivo</option>
                    </select>
                </div>

                <div class="options" id="rotateOptions" hidden>
                    <label for="rotateAngle">Como girar</label>
                    <select id="rotateAngle">
                        <option value="90" selected>90° no sentido horário</option>
                        <option value="270">90° no sentido anti-horário</option>
                        <option value="180">180° (de cabeça para baixo)</option>
                    </select>

                    <label for="rotatePages">Quais páginas</label>
                    <input type="text" id="rotatePages" inputmode="numeric" placeholder="Todas, ou por exemplo 1,3-5">
                </div>

                <div class="options" id="splitOptions" hidden>
                    <label for="splitPages">Páginas a separar</label>
                    <input type="text" id="splitPages" inputmode="numeric" placeholder="Por exemplo 1,3-5">
                    <small>O novo PDF leva só essas páginas, na ordem escrita.</small>
                </div>

                <div class="options" id="mergeOptions" hidden>
                    <label class="check">
                        <input type="checkbox" id="pageA4" checked>
                        Padronizar as páginas em A4
                    </label>
                    <small>Páginas maiores são reduzidas; as menores ficam centralizadas na folha.</small>
                </div>

                <div class="options" id="sizeOptions" hidden>
                    <label for="maxSize">Tamanho máximo do arquivo final (opcional)</label>
                    <div class="with-unit">
                        <input type="number" id="maxSize" min="0.1" step="0.1" inputmode="decimal" placeholder="Sem limite">
                        <span>MB</span>
                    </div>
                    <small>Passando disso, o PDF é compactado até caber (mínimo de 72 dpi). Com limite, o nível de compactação não vale.</small>
                </div>

            </div>

            <div class="actions" id="actions">
                <button type="button" class="primary" id="mergeButton" disabled aria-describedby="submitHint">Unir PDFs</button>
                <button type="button" class="secondary" id="clearButton" hidden>Limpar</button>
                <span class="hint" id="submitHint"></span>
            </div>

            <div id="message" class="message" role="status" aria-live="polite"></div>
            <button type="button" class="secondary" id="downloadAgain" hidden>Baixar de novo</button>

            <div id="signArea" class="sign-area" hidden>
                <p class="sign-help">Clique na página ou arraste o retângulo até onde o carimbo deve ficar.</p>
                <div class="sign-bar">
                    <div class="sign-nav">
                        <button type="button" class="secondary" id="signPrevious" aria-label="Página anterior">‹</button>
                        <span id="signPage"></span>
                        <button type="button" class="secondary" id="signNext" aria-label="Próxima página">›</button>
                    </div>
                    <button type="button" class="primary" id="signHere" disabled>Assinar aqui</button>
                    <button type="button" class="primary" id="signDownload" hidden>Baixar PDF assinado</button>
                </div>
                <div class="sign-sheet" id="signSheet">
                    <img id="signImage" alt="Página do documento" draggable="false">
                    <div class="sign-box" id="signBox" hidden>Carimbo</div>
                </div>
            </div>

            <dl id="infoResult" class="info-result" hidden></dl>

            <div id="textResult" class="text-result" hidden>
                <textarea id="textContent" rows="18" readonly aria-label="Texto reconhecido"></textarea>
                <button type="button" class="secondary" id="copyText">Copiar texto</button>
            </div>

        </section>
    </main>

    <?php foreach (['ui', 'results', 'assinar', 'tools', 'files', 'app'] as $script): ?>
    <script src="<?= $asset("js/{$script}.js") ?>"></script>
    <?php endforeach; ?>

</body>

</html>

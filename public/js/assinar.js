// "Assinar com meu token": envia o PDF, mostra as páginas para escolher o lugar do carimbo, abre o programa de assinatura do
// computador pelo link tiroassinar: e baixa o assinado. A chave e o PIN nunca passam pelo navegador (src/PdfSignDesk.php).
(function () {
    'use strict';

    // Tamanho do carimbo em pontos e resolução da imagem da página (PdfSignBox e PdfPageImage).
    const STAMP = { width: 210, height: 60 };
    const POINTS_PER_PIXEL = 72 / 80;
    const NO_SERVER = 'Não foi possível falar com o servidor. Verifique a conexão e tente novamente.';

    const byId = id => document.getElementById(id);
    const area = byId('signArea');
    const sheet = byId('signSheet');
    const image = byId('signImage');
    const box = byId('signBox');
    const here = byId('signHere');
    const downloadButton = byId('signDownload');

    // x e y: canto superior esquerdo do carimbo, em fração da página
    const state = { ticket: null, pages: 0, page: 1, x: 0.32, y: 0.75, width: 0, height: 0, grab: null, name: '', timer: null, waiting: false };

    async function call(fields) {
        const data = new FormData();

        for (const [name, value] of Object.entries(fields)) {
            data.append(name, value);
        }

        let response;

        try {
            response = await fetch('assinatura.php', { method: 'POST', body: data });
        } catch (error) {
            throw new Error(NO_SERVER);
        }

        if (!response.ok) {
            const failure = await response.json().catch(() => ({}));
            const error = new Error(failure.message || `O servidor não conseguiu processar o pedido (erro ${response.status}).`);

            error.expired = failure.error === 'expired';
            throw error;
        }

        return response;
    }

    function draw() {
        state.x = Math.min(Math.max(state.x, 0), 1 - state.width);
        state.y = Math.min(Math.max(state.y, 0), 1 - state.height);
        Object.assign(box.style, {
            left: state.x * 100 + '%', top: state.y * 100 + '%',
            width: state.width * 100 + '%', height: state.height * 100 + '%',
        });
    }

    async function show(page) {
        state.page = page;
        here.disabled = true;
        box.hidden = true;
        byId('signPage').textContent = `Página ${page} de ${state.pages}`;
        byId('signPrevious').disabled = state.waiting || page <= 1;
        byId('signNext').disabled = state.waiting || page >= state.pages;

        const ticket = state.ticket;

        try {
            const blob = await (await call({ acao: 'pagina', bilhete: ticket, pagina: page })).blob();

            // A resposta de uma página que já ficou para trás é descartada.
            if (ticket === state.ticket && page === state.page) {
                URL.revokeObjectURL(image.src);
                image.src = URL.createObjectURL(blob);
            }
        } catch (error) {
            showMessage(error.message, 'error');
        }
    }

    image.addEventListener('load', () => {
        state.width = Math.min(1, STAMP.width / (image.naturalWidth * POINTS_PER_PIXEL));
        state.height = Math.min(1, STAMP.height / (image.naturalHeight * POINTS_PER_PIXEL));
        box.hidden = false;
        here.disabled = state.waiting;
        draw();
    });

    function point(event) {
        const rect = sheet.getBoundingClientRect();

        return { x: (event.clientX - rect.left) / rect.width, y: (event.clientY - rect.top) / rect.height };
    }

    function move(event) {
        const at = point(event);

        state.x = at.x - state.grab.x;
        state.y = at.y - state.grab.y;
        draw();
    }

    sheet.addEventListener('pointerdown', event => {
        if (box.hidden || state.waiting) {
            return;
        }

        const at = point(event);

        // Pegou o carimbo: arrasta de onde pegou; clicou fora: o carimbo vem para o clique.
        state.grab = event.target === box
            ? { x: at.x - state.x, y: at.y - state.y }
            : { x: state.width / 2, y: state.height / 2 };
        sheet.setPointerCapture(event.pointerId);
        move(event);
    });
    sheet.addEventListener('pointermove', event => {
        if (state.grab) {
            move(event);
        }
    });

    for (const type of ['pointerup', 'pointercancel']) {
        sheet.addEventListener(type, () => {
            state.grab = null;
        });
    }

    byId('signPrevious').addEventListener('click', () => show(state.page - 1));
    byId('signNext').addEventListener('click', () => show(state.page + 1));

    async function download() {
        downloadButton.disabled = true;

        try {
            const blob = await (await call({ acao: 'baixar', bilhete: state.ticket })).blob();
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');

            link.href = url;
            link.download = state.name.replace(/\.pdf$/i, '') + '-assinado.pdf';
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);

            state.ticket = null;
            downloadButton.hidden = true;
            showMessage('PDF assinado baixado. Para conferir: validar.iti.gov.br.', 'success');
        } catch (error) {
            showMessage(error.message, 'error');
        } finally {
            downloadButton.disabled = false;
        }
    }

    downloadButton.addEventListener('click', download);

    async function watch() {
        const ticket = state.ticket;

        try {
            const status = await (await call({ acao: 'situacao', bilhete: ticket })).json();

            if (ticket !== state.ticket) {
                return;
            }

            if (status.assinado_por) {
                state.waiting = false;
                here.hidden = true;
                downloadButton.hidden = false;
                showMessage(`Assinado por ${status.assinado_por}.`, 'success');
                download();

                return;
            }
        } catch (error) {
            if (ticket !== state.ticket) {
                return;
            }

            if (error.expired) {
                state.ticket = null;
                showMessage('O pedido venceu sem a assinatura. Escolha o lugar de novo.', 'error');
                area.hidden = true;

                return;
            }
        }

        state.timer = setTimeout(watch, 4000);
    }

    here.addEventListener('click', async () => {
        here.disabled = true;

        try {
            await call({ acao: 'lugar', bilhete: state.ticket, stamp_page: state.page, stamp_x: state.x.toFixed(4), stamp_y: state.y.toFixed(4) });
        } catch (error) {
            here.disabled = false;
            showMessage(error.message, 'error');

            return;
        }

        state.waiting = true;
        byId('signPrevious').disabled = true;
        byId('signNext').disabled = true;
        location.href = 'tiroassinar://avulso/' + (location.protocol === 'https:' ? 'https' : 'http') + '/' + state.ticket;
        showMessage('Siga na janela do programa de assinatura. Se ela não abrir, o programa não está instalado neste computador.', 'info');
        clearTimeout(state.timer);
        state.timer = setTimeout(watch, 4000);
    });

    // Fecha a escolha e apaga do servidor o PDF que estava esperando.
    function close() {
        clearTimeout(state.timer);
        area.hidden = true;

        if (state.ticket) {
            call({ acao: 'cancelar', bilhete: state.ticket }).catch(() => {});
            state.ticket = null;
        }
    }

    async function open(file) {
        close();

        try {
            const request = await (await call({ acao: 'abrir', pdf: file })).json();

            Object.assign(state, { ticket: request.bilhete, pages: request.paginas, name: file.name, waiting: false });
            here.hidden = false;
            downloadButton.hidden = true;
            area.hidden = false;
            showMessage('Escolha o lugar do carimbo.', 'info');
            await show(1);
        } catch (error) {
            showMessage(error.message, 'error');
        }
    }

    window.pdfSign = { open, close };
})();

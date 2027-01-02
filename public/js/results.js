// O que a tela mostra sobre o resultado: informações, texto extraído e avisos.
const infoResult = byId('infoResult');
const textResult = byId('textResult');
const textContent = byId('textContent');

/* ------------------------------------------------------------
 * Informações do PDF
 * ---------------------------------------------------------- */
function showInfo(info) {
    const yesNo = value => (value ? 'sim' : 'não');
    const rows = [
        ['Tamanho', (info.bytes / 1048576).toLocaleString('pt-BR', { maximumFractionDigits: 2 }) + ' MB'],
        ['Páginas', info.pages ?? 'informe a senha para ver'],
        ['Senha para abrir', yesNo(info.password_required)],
    ];

    if (info.encrypted && !info.password_required) {
        rows.push(['Restrições (senha de proprietário)', 'sim']);
    }

    if (info.permissions) {
        const blocked = Object.entries({
            print: 'imprimir', copy: 'copiar texto', modify: 'editar',
            annotate: 'comentar', forms: 'preencher formulários', assemble: 'montar páginas',
        }).filter(([key]) => !info.permissions[key]).map(([, label]) => label);

        rows.push(['Bloqueado', blocked.length ? blocked.join(', ') : 'nada']);
    }

    if (info.signatures === null) {
        rows.push(['Assinatura digital', 'informe a senha para ver']);
    } else if (info.signatures.length === 0) {
        rows.push(['Assinatura digital', 'não']);
    } else {
        info.signatures.forEach((signature, index) => {
            const date = signature.date
                ? signature.date.split('-').reverse().join('/')
                : '';
            const parts = [
                signature.name,
                signature.document,
                date && 'em ' + date,
                signature.visible ? 'com carimbo visível' : 'sem carimbo visível',
            ].filter(Boolean);

            rows.push([
                info.signatures.length > 1 ? `Assinatura ${index + 1}` : 'Assinatura digital',
                parts.join(' · '),
            ]);
        });
    }

    infoResult.innerHTML = '';

    for (const [label, value] of rows) {
        const term = document.createElement('dt');
        const detail = document.createElement('dd');

        // textContent: nomes vêm do certificado, nunca como HTML.
        term.textContent = label;
        detail.textContent = String(value);
        infoResult.append(term, detail);
    }

    infoResult.hidden = false;
}

/* ------------------------------------------------------------
 * Texto extraído
 * ---------------------------------------------------------- */
function showText({ text, ocr_pages: ocrPages }) {
    textContent.value = text.length > 1
        ? text.map((page, index) => `--- Página ${index + 1} ---\n${page}`).join('\n\n')
        : text[0] ?? '';
    textResult.hidden = false;

    if (textContent.value.trim() === '') {
        showMessage('Nenhum texto foi encontrado no documento.', 'error');
    } else if (ocrPages.length > 0) {
        showMessage('Texto reconhecido a partir da imagem: confira antes de usar.', 'success');
    } else {
        showMessage('Texto extraído.', 'success');
    }
}

// Apaga o que foi mostrado na tela sobre o arquivo anterior.
function hideResults() {
    infoResult.hidden = true;
    textResult.hidden = true;
    textContent.value = '';
    byId('downloadAgain').hidden = true;
    window.pdfSign.close();
}

byId('copyText').addEventListener('click', () => {
    // select + execCommand: o navigator.clipboard não existe em HTTP.
    textContent.select();
    document.execCommand('copy');
    showMessage('Texto copiado.', 'success');
});

/* ------------------------------------------------------------
 * O que o servidor fez além de unir (cabeçalhos da resposta)
 * ---------------------------------------------------------- */
function resultNotes(response) {
    const notes = [];

    const signed = (response.headers.get('X-Pdf-Signed-Documents') || '')
        .split(',')
        .filter(value => value !== '');

    if (signed.length === 1) {
        notes.push(
            '1 documento tinha assinatura digital, que não vale na cópia: ' +
            'o carimbo foi mantido e um aviso foi incluído na borda da página.'
        );
    } else if (signed.length > 1) {
        notes.push(
            `${signed.length} documentos tinham assinatura digital, que não ` +
            'vale na cópia: os carimbos foram mantidos e um aviso foi ' +
            'incluído na borda das páginas.'
        );
    }

    const ocrPages = response.headers.get('X-Pdf-Ocr-Pages');

    if (ocrPages === '') {
        notes.push('O documento já tinha texto em todas as páginas.');
    }

    const dpi = response.headers.get('X-Pdf-Compression-Dpi');

    if (dpi) {
        notes.push(`Compactado a ${dpi} dpi para caber no tamanho máximo.`);
    }

    return notes;
}

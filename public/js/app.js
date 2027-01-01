const byId = id => document.getElementById(id);

const fileInput = byId('fileInput');
const dropzone = byId('dropzone');
const fileList = byId('fileList');
const toolButtons = document.querySelectorAll('.tool-button');

const rotateOptions = byId('rotateOptions');
const rotateAngle = byId('rotateAngle');
const rotatePages = byId('rotatePages');
const splitOptions = byId('splitOptions');
const splitPages = byId('splitPages');
const infoResult = byId('infoResult');
const textResult = byId('textResult');
const textContent = byId('textContent');
const copyText = byId('copyText');

const mergeButton = byId('mergeButton');
const clearButton = byId('clearButton');

const compressionOptions = byId('compressionOptions');
const compressionLevel = byId('compressionLevel');

const mergeOptions = byId('mergeOptions');
const pageA4 = byId('pageA4');

const sizeOptions = byId('sizeOptions');
const maxSize = byId('maxSize');

const singlePasswordOptions = byId('singlePasswordOptions');
const singlePassword = byId('singlePassword');

const dropzoneTitle = byId('dropzoneTitle');
const dropzoneText = byId('dropzoneText');

const message = byId('message');

const PDF = { types: ['application/pdf'], accept: 'application/pdf,.pdf' };
const IMAGE = { types: ['image/jpeg', 'image/png'], accept: 'image/jpeg,image/png,.jpg,.jpeg,.png' };

const ONE_PDF = {
    accepts: [PDF],
    title: 'Selecione um arquivo PDF',
    text: 'Clique aqui ou arraste um PDF para esta área.',
};

// PDF ou uma foto do documento: o que as ferramentas de texto recebem.
const ONE_DOCUMENT = {
    accepts: [PDF, IMAGE],
    title: 'Selecione um PDF ou uma imagem',
    text: 'Clique aqui ou arraste um PDF, JPG ou PNG para esta área.',
    wrongType: 'Selecione um PDF ou uma imagem JPG ou PNG.',
};

/* ------------------------------------------------------------
 * O que cada ferramenta tem de próprio. O restante da tela só lê daqui.
 *
 *   list       lista ordenável de arquivos (senão, um arquivo só)
 *   minFiles   arquivos necessários para enviar
 *   fileField  nome do campo dos arquivos no envio
 *   passwords  senha em cada PDF da lista
 *   maxSize    aceita tamanho máximo
 *   options    painel de opções próprias
 *   fields     campos próprios do envio
 *   respond    o que fazer com a resposta (padrão: baixar o PDF)
 * ---------------------------------------------------------- */
const TOOLS = {
    merge: {
        list: true,
        minFiles: 2,
        fileField: 'pdf[]',
        passwords: true,
        maxSize: true,
        options: mergeOptions,
        fields: () => ({ page_size: pageA4.checked ? 'a4' : 'original' }),
        accepts: [PDF, IMAGE],
        title: 'Selecione os arquivos PDF ou imagens',
        text: 'Clique aqui ou arraste os arquivos para esta área. ' +
            'Imagens JPG e PNG entram como uma página cada.',
        button: 'Unir PDFs',
        progress: 'Processando PDFs...',
        success: 'PDF criado com sucesso.',
        skipped: 'Só PDFs e imagens JPG ou PNG podem ser unidos; os demais foram ignorados.',
    },
    image_to_pdf: {
        list: true,
        minFiles: 1,
        fileField: 'image[]',
        maxSize: true,
        accepts: [IMAGE],
        title: 'Selecione as imagens',
        text: 'Clique aqui ou arraste imagens JPG ou PNG. ' +
            'Cada imagem vira uma página A4 do PDF.',
        button: 'Converter em PDF',
        progress: 'Convertendo imagens...',
        success: 'PDF criado com sucesso.',
        skipped: 'Só imagens JPG ou PNG podem ser convertidas; as demais foram ignoradas.',
    },
    compress: {
        ...ONE_PDF,
        maxSize: true,
        options: compressionOptions,
        fields: () => ({ level: compressionLevel.value }),
        button: 'Compactar PDF',
        progress: 'Compactando PDF...',
        success: 'PDF compactado com sucesso.',
    },
    remove_password: {
        ...ONE_PDF,
        title: 'Selecione um arquivo PDF protegido',
        button: 'Remover senha',
        progress: 'Removendo senha...',
        success: 'Senha removida com sucesso.',
    },
    rotate: {
        ...ONE_PDF,
        options: rotateOptions,
        fields: () => ({ angle: rotateAngle.value, pages: rotatePages.value }),
        button: 'Girar páginas',
        progress: 'Girando páginas...',
        success: 'Páginas giradas com sucesso.',
    },
    split: {
        ...ONE_PDF,
        maxSize: true,
        options: splitOptions,
        fields: () => ({ pages: splitPages.value }),
        button: 'Separar páginas',
        progress: 'Separando páginas...',
        success: 'PDF criado com as páginas escolhidas.',
    },
    ocr: {
        ...ONE_DOCUMENT,
        maxSize: true,
        button: 'Tornar pesquisável',
        progress: 'Reconhecendo o texto... leva alguns segundos por página.',
        success: 'PDF pesquisável criado.',
    },
    extract_text: {
        ...ONE_DOCUMENT,
        button: 'Extrair texto',
        progress: 'Reconhecendo o texto... leva alguns segundos por página.',
        respond: async response => {
            showText(await response.json());
        },
    },
    info: {
        ...ONE_PDF,
        text: 'Mostra páginas, tamanho, senha e assinaturas, sem alterar o arquivo.',
        button: 'Ver informações',
        progress: 'Lendo o PDF...',
        respond: async response => {
            showInfo(await response.json());
            clearMessage();
        },
    },
    sign: {
        ...ONE_PDF,
        text: 'Envie um PDF sem senha e sem assinatura. Você escolhe o lugar do carimbo e assina com o token do seu computador.',
        noPassword: true,
        button: 'Escolher o lugar do carimbo',
        progress: 'Abrindo o PDF...',
        run: file => window.pdfSign.open(file),
    },
};

let files = [];
let operation = 'merge';
let tool = TOOLS[operation];

function acceptedTypes() {
    return tool.accepts.flatMap(kind => kind.types);
}

function isImage(file) {
    return IMAGE.types.includes(file.type);
}

function updateSubmit() {
    mergeButton.disabled = files.length < (tool.minFiles ?? 1);
}

/* ------------------------------------------------------------
 * Alternância entre ferramentas
 * ---------------------------------------------------------- */
function setOperation(newOperation) {
    operation = newOperation;
    tool = TOOLS[operation];

    toolButtons.forEach(button => {
        button.classList.toggle('active', button.dataset.operation === operation);
    });

    for (const { options } of Object.values(TOOLS)) {
        if (options) {
            options.hidden = options !== tool.options;
        }
    }

    hideResults();
    sizeOptions.hidden = !tool.maxSize;
    updateLevel();
    singlePasswordOptions.hidden = Boolean(tool.list || tool.noPassword);

    fileInput.multiple = Boolean(tool.list);
    fileInput.accept = tool.accepts.map(kind => kind.accept).join(',');

    dropzoneTitle.textContent = tool.title;
    dropzoneText.textContent = tool.text;
    mergeButton.textContent = tool.button;

    singlePassword.value = '';
    clearPasswordHighlights();
    files = [];

    renderFiles();
    clearMessage();
}

// Com tamanho máximo, a compactação segue o limite e o nível não vale.
function updateLevel() {
    compressionLevel.disabled = maxSize.value.trim() !== '';
}

maxSize.addEventListener('input', updateLevel);

toolButtons.forEach(button => {
    button.addEventListener('click', () => setOperation(button.dataset.operation));
});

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
    window.pdfSign.close();
}

copyText.addEventListener('click', () => {
    // select + execCommand: o navigator.clipboard não existe em HTTP.
    textContent.select();
    document.execCommand('copy');
    showMessage('Texto copiado.', 'success');
});

/* ------------------------------------------------------------
 * Mensagens
 * ---------------------------------------------------------- */
function showMessage(text, type) {
    message.textContent = text;
    message.className = 'message ' + type;
}

function clearMessage() {
    message.textContent = '';
    message.className = 'message';
}

/* ------------------------------------------------------------
 * Adicionar arquivos
 * ---------------------------------------------------------- */
function addFiles(selectedFiles) {
    if (!tool.list) {
        const file = selectedFiles[0];

        if (!file || !acceptedTypes().includes(file.type)) {
            showMessage(tool.wrongType ?? 'Selecione um arquivo PDF.', 'error');
            return;
        }

        files = [{ file: file, password: '' }];
        hideResults();
        renderFiles();
        clearMessage();
        return;
    }

    let skipped = 0;

    for (const file of selectedFiles) {
        if (!acceptedTypes().includes(file.type)) {
            skipped++;
            continue;
        }

        const alreadyExists = files.some(
            existing =>
                existing.file.name === file.name &&
                existing.file.size === file.size &&
                existing.file.lastModified === file.lastModified
        );

        if (!alreadyExists) {
            files.push({ file: file, password: '' });
        }
    }

    renderFiles();

    if (skipped > 0) {
        showMessage(tool.skipped, 'error');
    } else {
        clearMessage();
    }
}

/* ------------------------------------------------------------
 * Renderização da lista
 * ---------------------------------------------------------- */
function renderFiles() {
    fileList.innerHTML = '';

    if (files.length === 0) {
        fileList.innerHTML = `
            <div class="empty">
                Nenhum arquivo selecionado.
            </div>
        `;

        updateSubmit();
        return;
    }

    files.forEach((item, index) => {
        const element = document.createElement('div');

        element.className = 'file-item';
        element.draggable = Boolean(tool.list);
        const withPassword = tool.passwords && !isImage(item.file);

        element.innerHTML = `
            ${
                tool.list
                    ? '<span class="drag-handle">☰</span>'
                    : ''
            }

            <span class="file-name"></span>

            ${
                withPassword
                    ? `<input
                        type="password"
                        class="password"
                        placeholder="Senha (se houver)">`
                    : ''
            }

            <button
                type="button"
                class="remove"
                title="Remover">
                ×
            </button>
        `;

        // textContent evita injeção de HTML no nome do arquivo.
        element.querySelector('.file-name').textContent = item.file.name;

        element.querySelector('.remove').addEventListener('click', () => {
            files.splice(index, 1);
            renderFiles();
            clearMessage();
        });

        if (withPassword) {
            const passwordInput = element.querySelector('.password');

            // Atribuição programática: evita quebra de atributo quando a
            // senha contém aspas (" ou ').
            passwordInput.value = item.password;

            passwordInput.addEventListener('input', event => {
                files[index].password = event.target.value;
            });
        }

        if (tool.list) {
            element.addEventListener('dragstart', event => {
                event.dataTransfer.setData('text/plain', String(index));
                event.dataTransfer.effectAllowed = 'move';
                element.classList.add('dragging');
            });

            element.addEventListener('dragend', () => {
                element.classList.remove('dragging');
            });

            element.addEventListener('dragover', event => {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
            });

            element.addEventListener('drop', event => {
                event.preventDefault();

                const raw = event.dataTransfer.getData('text/plain');

                if (raw === '') {
                    return;
                }

                const fromIndex = Number(raw);

                if (
                    !Number.isInteger(fromIndex) ||
                    fromIndex < 0 ||
                    fromIndex >= files.length ||
                    fromIndex === index
                ) {
                    return;
                }

                const [movedFile] = files.splice(fromIndex, 1);
                files.splice(index, 0, movedFile);

                renderFiles();
            });
        }

        fileList.appendChild(element);
    });

    updateSubmit();
}

/* ------------------------------------------------------------
 * Destaques de "senha necessária"
 * ---------------------------------------------------------- */
function highlightPasswordRequired(indices) {
    clearPasswordHighlights();

    indices.forEach(index => {
        const element = fileList.children[index];

        if (!element) {
            return;
        }

        element.classList.add('needs-password');

        const passwordInput = element.querySelector('.password');

        if (passwordInput) {
            passwordInput.classList.add('required');
        }
    });

    const firstInput = fileList.querySelector(
        '.file-item.needs-password .password'
    );

    if (firstInput) {
        firstInput.focus();
    }
}

function highlightSinglePasswordRequired() {
    singlePassword.classList.add('required');
    singlePassword.focus();
}

// Destaca o que precisa de senha: os arquivos da lista ou o campo único.
function highlightPassword(indices) {
    if (tool.list) {
        highlightPasswordRequired(indices);
    } else {
        highlightSinglePasswordRequired();
    }
}

function clearPasswordHighlights() {
    fileList.querySelectorAll('.needs-password').forEach(el => {
        el.classList.remove('needs-password');
    });

    fileList.querySelectorAll('.password.required').forEach(el => {
        el.classList.remove('required');
    });

    singlePassword.classList.remove('required');
}

/* ------------------------------------------------------------
 * Drag & drop no dropzone
 * ---------------------------------------------------------- */
fileInput.addEventListener('change', event => {
    addFiles(event.target.files);
    fileInput.value = '';
});

dropzone.addEventListener('dragover', event => {
    event.preventDefault();
    dropzone.classList.add('dragover');
});

dropzone.addEventListener('dragleave', () => {
    dropzone.classList.remove('dragover');
});

dropzone.addEventListener('drop', event => {
    event.preventDefault();
    dropzone.classList.remove('dragover');

    addFiles(event.dataTransfer.files);
});

clearButton.addEventListener('click', () => {
    files = [];
    singlePassword.value = '';
    hideResults();
    renderFiles();
    clearMessage();
    clearPasswordHighlights();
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

/* ------------------------------------------------------------
 * Envio
 * ---------------------------------------------------------- */

// Tamanho máximo em bytes; null = sem limite. Lança erro se for inválido.
function maxBytes() {
    if (!tool.maxSize || maxSize.value.trim() === '') {
        return null;
    }

    const megabytes = Number(maxSize.value.replace(',', '.'));

    if (!Number.isFinite(megabytes) || megabytes <= 0) {
        throw new Error('Informe um tamanho máximo maior que zero.');
    }

    return Math.floor(megabytes * 1024 * 1024);
}

function buildForm() {
    const formData = new FormData();

    formData.append('operation', operation);

    if (tool.list) {
        for (const item of files) {
            formData.append(tool.fileField, item.file);

            if (tool.passwords) {
                formData.append('password[]', item.password);
            }
        }
    } else {
        formData.append('pdf', files[0].file);
        formData.append('password', singlePassword.value);
    }

    for (const [name, value] of Object.entries(tool.fields?.() ?? {})) {
        formData.append(name, value);
    }

    const limit = maxBytes();

    if (limit !== null) {
        formData.append('max_bytes', String(limit));
    }

    return formData;
}

// Mostra o erro que veio do servidor.
async function showFailure(response) {
    const contentType = response.headers.get('content-type') || '';

    // Página de erro do nginx ou do PHP: não é texto para o usuário.
    if (!contentType.includes('application/json')) {
        throw new Error(
            response.status === 413
                ? 'O envio excede o tamanho máximo permitido pelo servidor.'
                : `O servidor não conseguiu processar o pedido (erro ${response.status}).`
        );
    }

    const data = await response.json();

    if (data.error === 'password_required') {
        highlightPassword(data.indices || []);
        showMessage(
            tool.list
                ? 'Os arquivos destacados precisam de senha. Preencha os campos e tente novamente.'
                : 'Este PDF precisa de senha. Informe a senha e tente novamente.',
            'error'
        );
        return;
    }

    if (data.error === 'invalid_password') {
        highlightPassword(data.indices || []);
    } else if (tool.list && Array.isArray(data.indices)) {
        highlightPasswordRequired(data.indices);
    }

    showMessage(data.message || 'Erro desconhecido.', 'error');
}

// Resposta com o PDF: baixa e conta o que foi feito.
async function download(response) {
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = 'resultado.pdf';

    document.body.appendChild(link);
    link.click();
    link.remove();

    URL.revokeObjectURL(url);

    showMessage([tool.success, ...resultNotes(response)].join(' '), 'success');
}

mergeButton.addEventListener('click', async () => {
    if (files.length < (tool.minFiles ?? 1)) {
        return;
    }

    // Ferramenta com passos próprios na tela (assinar).
    if (tool.run) {
        mergeButton.disabled = true;
        showMessage(tool.progress, 'info');

        try {
            await tool.run(files[0].file);
        } finally {
            updateSubmit();
        }

        return;
    }

    let formData;

    try {
        formData = buildForm();
    } catch (error) {
        showMessage(error.message, 'error');
        return;
    }

    mergeButton.disabled = true;
    clearButton.disabled = true;

    showMessage(tool.progress, 'info');

    try {
        const response = await fetch('', {
            method: 'POST',
            body: formData
        });

        if (!response.ok) {
            await showFailure(response);
            return;
        }

        await (tool.respond ?? download)(response);
        clearPasswordHighlights();
    } catch (error) {
        // fetch() sem resposta lança TypeError, com texto em inglês.
        showMessage(
            error instanceof TypeError
                ? 'Não foi possível falar com o servidor. Verifique a conexão e tente novamente.'
                : error.message || 'Erro ao processar o PDF.',
            'error'
        );
    } finally {
        clearButton.disabled = false;
        updateSubmit();
    }
});

setOperation('merge');
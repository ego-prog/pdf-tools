const fileInput = document.getElementById('fileInput');
const dropzone = document.getElementById('dropzone');
const fileList = document.getElementById('fileList');

const mergeTool = document.getElementById('mergeTool');
const imageTool = document.getElementById('imageTool');
const compressTool = document.getElementById('compressTool');
const removeTool = document.getElementById('removeTool');
const infoTool = document.getElementById('infoTool');
const rotateTool = document.getElementById('rotateTool');
const rotateOptions = document.getElementById('rotateOptions');
const rotateAngle = document.getElementById('rotateAngle');
const rotatePages = document.getElementById('rotatePages');
const infoResult = document.getElementById('infoResult');

const mergeButton = document.getElementById('mergeButton');
const clearButton = document.getElementById('clearButton');

const compressionOptions = document.getElementById('compressionOptions');
const compressionLevel = document.getElementById('compressionLevel');

const sizeOptions = document.getElementById('sizeOptions');
const maxSize = document.getElementById('maxSize');

const singlePasswordOptions = document.getElementById('singlePasswordOptions');
const singlePassword = document.getElementById('singlePassword');

const dropzoneTitle = document.getElementById('dropzoneTitle');
const dropzoneText = document.getElementById('dropzoneText');

const message = document.getElementById('message');

let files = [];
let operation = 'merge';

const PDF_TYPES = ['application/pdf'];
const IMAGE_TYPES = ['image/jpeg', 'image/png'];

// Unir e Imagem para PDF trabalham com uma lista ordenável de arquivos.
function isList() {
    return operation === 'merge' || operation === 'image_to_pdf';
}

function acceptedTypes() {
    if (operation === 'merge') {
        return [...PDF_TYPES, ...IMAGE_TYPES];
    }

    return operation === 'image_to_pdf' ? IMAGE_TYPES : PDF_TYPES;
}

function isImage(file) {
    return IMAGE_TYPES.includes(file.type);
}

function minimumFiles() {
    return operation === 'merge' ? 2 : 1;
}

function updateSubmit() {
    mergeButton.disabled = isList()
        ? files.length < minimumFiles()
        : files.length !== 1;
}

/* ------------------------------------------------------------
 * Alternância entre ferramentas
 * ---------------------------------------------------------- */
function setOperation(newOperation) {
    operation = newOperation;

    const isMerge = operation === 'merge';
    const isImages = operation === 'image_to_pdf';
    const isCompress = operation === 'compress';
    const isRemove = operation === 'remove_password';
    const isInfo = operation === 'info';
    const isRotate = operation === 'rotate';

    rotateTool.classList.toggle('active', isRotate);
    rotateOptions.hidden = !isRotate;

    infoTool.classList.toggle('active', isInfo);
    infoResult.hidden = true;
    mergeTool.classList.toggle('active', isMerge);
    imageTool.classList.toggle('active', isImages);
    compressTool.classList.toggle('active', isCompress);
    removeTool.classList.toggle('active', isRemove);

    compressionOptions.hidden = !isCompress;
    sizeOptions.hidden = !(isList() || isCompress);
    updateLevel();
    singlePasswordOptions.hidden = isList();

    fileInput.multiple = isList();
    fileInput.accept = isMerge
        ? 'application/pdf,.pdf,image/jpeg,image/png,.jpg,.jpeg,.png'
        : isImages
            ? 'image/jpeg,image/png,.jpg,.jpeg,.png'
            : 'application/pdf,.pdf';

    if (isMerge) {
        dropzoneTitle.textContent = 'Selecione os arquivos PDF ou imagens';
        dropzoneText.textContent =
            'Clique aqui ou arraste os arquivos para esta área. ' +
            'Imagens JPG e PNG entram como uma página cada.';
        mergeButton.textContent = 'Unir PDFs';
    } else if (isImages) {
        dropzoneTitle.textContent = 'Selecione as imagens';
        dropzoneText.textContent =
            'Clique aqui ou arraste imagens JPG ou PNG. ' +
            'Cada imagem vira uma página A4 do PDF.';
        mergeButton.textContent = 'Converter em PDF';
    } else if (isCompress) {
        dropzoneTitle.textContent = 'Selecione um arquivo PDF';
        dropzoneText.textContent =
            'Clique aqui ou arraste um PDF para esta área.';
        mergeButton.textContent = 'Compactar PDF';
    } else if (isRotate) {
        dropzoneTitle.textContent = 'Selecione um arquivo PDF';
        dropzoneText.textContent =
            'Clique aqui ou arraste um PDF para esta área.';
        mergeButton.textContent = 'Girar páginas';
    } else if (isInfo) {
        dropzoneTitle.textContent = 'Selecione um arquivo PDF';
        dropzoneText.textContent =
            'Mostra páginas, tamanho, senha e assinaturas, sem alterar o arquivo.';
        mergeButton.textContent = 'Ver informações';
    } else {
        dropzoneTitle.textContent = 'Selecione um arquivo PDF protegido';
        dropzoneText.textContent =
            'Clique aqui ou arraste um PDF para esta área.';
        mergeButton.textContent = 'Remover senha';
    }

    singlePassword.value = '';
    files = [];

    renderFiles();
    clearMessage();
}

// Com tamanho máximo, a compactação segue o limite e o nível não vale.
function updateLevel() {
    compressionLevel.disabled = maxSize.value.trim() !== '';
}

maxSize.addEventListener('input', updateLevel);

mergeTool.addEventListener('click', () => setOperation('merge'));
imageTool.addEventListener('click', () => setOperation('image_to_pdf'));
compressTool.addEventListener('click', () => setOperation('compress'));
removeTool.addEventListener('click', () => setOperation('remove_password'));
infoTool.addEventListener('click', () => setOperation('info'));
rotateTool.addEventListener('click', () => setOperation('rotate'));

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
    if (!isList()) {
        const file = selectedFiles[0];

        if (!file || file.type !== 'application/pdf') {
            showMessage('Selecione um arquivo PDF.', 'error');
            return;
        }

        files = [{ file: file, password: '' }];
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
        showMessage(
            operation === 'merge'
                ? 'Só PDFs e imagens JPG ou PNG podem ser unidos; os demais foram ignorados.'
                : 'Só imagens JPG ou PNG podem ser convertidas; as demais foram ignoradas.',
            'error'
        );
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
        element.draggable = isList();
        const withPassword = operation === 'merge' && !isImage(item.file);

        element.innerHTML = `
            ${
                isList()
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

        if (isList()) {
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
    infoResult.hidden = true;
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

    const dpi = response.headers.get('X-Pdf-Compression-Dpi');

    if (dpi) {
        notes.push(`Compactado a ${dpi} dpi para caber no tamanho máximo.`);
    }

    return notes;
}

/* ------------------------------------------------------------
 * Envio
 * ---------------------------------------------------------- */
mergeButton.addEventListener('click', async () => {
    if (files.length === 0) {
        return;
    }

    if (operation === 'merge' && files.length < 2) {
        showMessage('É necessário selecionar pelo menos dois arquivos.', 'error');
        return;
    }

    const formData = new FormData();

    formData.append('operation', operation);

    if (isList()) {
        for (const item of files) {
            if (operation === 'merge') {
                formData.append('pdf[]', item.file);
                formData.append('password[]', item.password);
            } else {
                formData.append('image[]', item.file);
            }
        }

    } else {
        formData.append('pdf', files[0].file);
        formData.append('password', singlePassword.value);

        if (operation === 'compress') {
            formData.append('level', compressionLevel.value);
        }

        if (operation === 'rotate') {
            formData.append('angle', rotateAngle.value);
            formData.append('pages', rotatePages.value);
        }
    }

    if (!sizeOptions.hidden && maxSize.value.trim() !== '') {
        const megabytes = Number(maxSize.value.replace(',', '.'));

        if (!Number.isFinite(megabytes) || megabytes <= 0) {
            showMessage('Informe um tamanho máximo maior que zero.', 'error');
            return;
        }

        formData.append('max_bytes', String(Math.floor(megabytes * 1024 * 1024)));
    }

    mergeButton.disabled = true;
    clearButton.disabled = true;

    const labels = {
        merge: 'Processando PDFs...',
        image_to_pdf: 'Convertendo imagens...',
        compress: 'Compactando PDF...',
        remove_password: 'Removendo senha...',
        info: 'Lendo o PDF...',
        rotate: 'Girando páginas...',
    };

    showMessage(labels[operation], 'info');

    try {
        const response = await fetch('', {
            method: 'POST',
            body: formData
        });

        if (!response.ok) {
            const contentType = response.headers.get('content-type') || '';

            if (contentType.includes('application/json')) {
                const data = await response.json();

                if (data.error === 'password_required') {
                    if (isList()) {
                        highlightPasswordRequired(data.indices || []);
                        showMessage(
                            'Os arquivos destacados precisam de senha. ' +
                            'Preencha os campos e tente novamente.',
                            'error'
                        );
                    } else {
                        highlightSinglePasswordRequired();
                        showMessage(
                            'Este PDF precisa de senha. ' +
                            'Informe a senha e tente novamente.',
                            'error'
                        );
                    }
                    return;
                }

                if (data.error === 'invalid_password') {
                    if (isList()) {
                        highlightPasswordRequired(data.indices || []);
                    } else {
                        highlightSinglePasswordRequired();
                    }

                    showMessage(data.message, 'error');
                    return;
                }

                if (isList() && Array.isArray(data.indices)) {
                    highlightPasswordRequired(data.indices);
                }

                throw new Error(data.message || 'Erro desconhecido.');
            }

            const error = await response.text();
            throw new Error(error);
        }

        if (operation === 'info') {
            showInfo(await response.json());
            clearMessage();
            clearPasswordHighlights();
            return;
        }

        const blob = await response.blob();
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');

        link.href = url;
        link.download = 'resultado.pdf';

        document.body.appendChild(link);
        link.click();
        link.remove();

        URL.revokeObjectURL(url);

        const successLabels = {
            merge: 'PDF criado com sucesso.',
            image_to_pdf: 'PDF criado com sucesso.',
            compress: 'PDF compactado com sucesso.',
            remove_password: 'Senha removida com sucesso.',
            rotate: 'Páginas giradas com sucesso.',
        };

        showMessage(
            [successLabels[operation], ...resultNotes(response)].join(' '),
            'success'
        );
        clearPasswordHighlights();
    } catch (error) {
        showMessage(error.message || 'Erro ao processar o PDF.', 'error');
    } finally {
        clearButton.disabled = false;
        updateSubmit();
    }
});

setOperation('merge');
// A tela: botões das ferramentas, troca entre elas e envio.
const clearButton = byId('clearButton');
const compressionLevel = byId('compressionLevel');
const sizeOptions = byId('sizeOptions');
const maxSize = byId('maxSize');
const singlePasswordOptions = byId('singlePasswordOptions');
const dropzoneTitle = byId('dropzoneTitle');
const dropzoneText = byId('dropzoneText');

let operation = 'merge';

const toolButtons = Object.entries(TOOLS).map(([name, { label }]) => {
    const button = document.createElement('button');

    button.type = 'button';
    button.className = 'tool-button';
    button.dataset.operation = name;
    button.textContent = label;
    byId('tools').appendChild(button);

    return button;
});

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

clearButton.addEventListener('click', () => {
    files = [];
    singlePassword.value = '';
    hideResults();
    renderFiles();
    clearMessage();
    clearPasswordHighlights();
});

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
async function download(response, sent) {
    saveFile(await response.blob(), 'resultado.pdf');
    showMessage([sent.success, ...resultNotes(response)].join(' '), 'success');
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

    const sent = tool;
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

        await (sent.respond ?? download)(response, sent);
        clearPasswordHighlights();
    } catch (error) {
        // fetch() sem resposta lança TypeError, com texto em inglês.
        showMessage(
            error instanceof TypeError
                ? NO_SERVER
                : error.message || 'Erro ao processar o PDF.',
            'error'
        );
    } finally {
        clearButton.disabled = false;
        updateSubmit();
    }
});

setOperation(operation);

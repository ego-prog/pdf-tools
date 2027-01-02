// A tela: botões das ferramentas, troca entre elas e envio.
const clearButton = byId('clearButton');
const compressionLevel = byId('compressionLevel');
const sizeOptions = byId('sizeOptions');
const maxSize = byId('maxSize');
const toolSelect = byId('toolSelect');
const downloadAgain = byId('downloadAgain');

let operation = 'merge';
let lastFile = null; // o último resultado, só na memória desta página

const groups = {};
const toolButtons = Object.entries(TOOLS).map(([name, { group, label }]) => {
    if (!groups[group]) {
        const box = element('div', 'tool-group');
        const options = document.createElement('optgroup');
        const title = element('span', 'group-title', group);

        box.appendChild(title);
        options.label = group;
        byId('tools').appendChild(box);
        toolSelect.appendChild(options);
        groups[group] = { box, options };
    }

    const button = element('button', 'tool-button', label);

    button.type = 'button';
    button.dataset.operation = name;
    groups[group].box.appendChild(button);
    groups[group].options.appendChild(new Option(label, name));

    return button;
});

/* ------------------------------------------------------------
 * Alternância entre ferramentas
 * ---------------------------------------------------------- */
function setOperation(newOperation) {
    operation = newOperation;
    tool = TOOLS[operation];

    toolButtons.forEach(button => {
        const active = button.dataset.operation === operation;

        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', String(active));
    });
    toolSelect.value = operation;

    for (const { options } of Object.values(TOOLS)) {
        if (options) {
            options.hidden = options !== tool.options;
        }
    }

    sizeOptions.hidden = !tool.maxSize;
    updateLevel();

    byId('toolTitle').textContent = tool.label;
    byId('toolDescription').textContent = tool.description;
    fileInput.multiple = Boolean(tool.list);
    fileInput.accept = tool.accepts.map(kind => kind.accept).join(',');
    mergeButton.textContent = tool.button;

    // Os arquivos já escolhidos seguem para a ferramenta nova, se servirem nela.
    const kept = files.filter(item => acceptedTypes().includes(item.file.type));
    const dropped = files.length - (tool.list ? kept.length : Math.min(kept.length, 1));

    files = tool.list ? kept : kept.slice(0, 1);
    files.forEach(item => {
        item.askPassword = item.askPassword || Boolean(tool.passwordOpen);
    });

    filesChanged();

    if (dropped > 0) {
        showMessage(
            dropped === 1
                ? '1 arquivo saiu da lista: esta ferramenta não o usa.'
                : `${dropped} arquivos saíram da lista: esta ferramenta não os usa.`,
            'info quiet'
        );
    }
}

// Com tamanho máximo, a compactação segue o limite e o nível não vale.
function updateLevel() {
    compressionLevel.disabled = maxSize.value.trim() !== '';
}

maxSize.addEventListener('input', updateLevel);
byId('splitPages').addEventListener('input', updateSubmit);

toolButtons.forEach(button => {
    button.addEventListener('click', () => setOperation(button.dataset.operation));
});
toolSelect.addEventListener('change', () => setOperation(toolSelect.value));

clearButton.addEventListener('click', () => {
    files = [];
    filesChanged();
});

// Enter num campo de texto envia, como num formulário.
byId('settings').addEventListener('keydown', event => {
    if (event.key === 'Enter' && event.target.matches('input')) {
        mergeButton.click();
    }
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
        formData.append('password', files[0].password);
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
                ? 'Os arquivos destacados precisam de senha. Preencha e envie de novo.'
                : 'Este PDF precisa de senha. Preencha e envie de novo.',
            'error'
        );
        return;
    }

    if (data.error === 'invalid_password') {
        highlightPassword(data.indices || []);
    } else if (Array.isArray(data.indices)) {
        highlightFiles(data.indices);
    }

    showMessage(data.message || 'Erro desconhecido.', 'error');
}

// Resposta com o PDF: baixa, deixa baixar de novo e conta o que foi feito.
async function download(response, sent, name) {
    lastFile = { blob: await response.blob(), name };
    saveFile(lastFile.blob, name);
    downloadAgain.hidden = false;
    showMessage([sent.success, `Tamanho: ${formatSize(lastFile.blob.size)}.`, ...resultNotes(response)].join(' '), 'success');
}

downloadAgain.addEventListener('click', () => saveFile(lastFile.blob, lastFile.name));

// contrato.pdf compactado sai como contrato-compactado.pdf.
function resultName(sent) {
    const base = files.length === 1 || !sent.list ? files[0].file.name.replace(/\.[^.]+$/, '') : '';

    return base ? `${base}-${sent.suffix}.pdf` : `${sent.suffix}.pdf`;
}

mergeButton.addEventListener('click', async () => {
    if (pending() !== '') {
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
    const name = tool.suffix ? resultName(tool) : '';
    let formData;

    try {
        formData = buildForm();
    } catch (error) {
        showMessage(error.message, 'error');
        return;
    }

    mergeButton.disabled = true;
    clearButton.disabled = true;
    downloadAgain.hidden = true;
    clearPasswordHighlights();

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

        await (sent.respond ?? download)(response, sent, name);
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

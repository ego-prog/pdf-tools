// Os arquivos escolhidos: entrada (clique e arrastar), lista ordenável e senhas.
const fileInput = byId('fileInput');
const dropzone = byId('dropzone');
const fileList = byId('fileList');
const mergeButton = byId('mergeButton');

let files = [];
let tool = null; // a ferramenta aberta, de TOOLS

function acceptedTypes() {
    return tool.accepts.flatMap(kind => kind.types);
}

function isImage(file) {
    return IMAGE.types.includes(file.type);
}

// Por que o envio ainda não pode ser feito; vazio quando pode.
function pending() {
    const needed = tool.minFiles ?? 1;

    if (files.length === 0) {
        return needed > 1 ? `Escolha pelo menos ${needed} arquivos.` : 'Escolha um arquivo para continuar.';
    }

    if (files.length < needed) {
        return `Adicione mais ${needed - files.length} arquivo.`;
    }

    return tool.missing?.() ?? '';
}

function updateSubmit() {
    const reason = pending();

    mergeButton.disabled = reason !== '';
    byId('submitHint').textContent = reason;
}

// A tela conforme há ou não arquivos: opções e "Limpar" só fazem sentido com eles.
function updateLayout() {
    const any = files.length > 0;
    const many = Boolean(tool.list);

    byId('settings').hidden = !any;
    byId('clearButton').hidden = !any;
    byId('listHelp').hidden = !(many && files.length > 1);
    dropzone.classList.toggle('compact', any);
    byId('dropzoneTitle').textContent = any
        ? (many ? 'Adicionar mais arquivos' : 'Trocar o arquivo')
        : (many ? 'Escolher arquivos' : 'Escolher arquivo');
    updateSubmit();
}

// O PDF com senha traz "/Encrypt" no começo ou no fim: o campo de senha já abre.
async function looksProtected(file) {
    const size = 65536;
    const parts = await Promise.all([file.slice(0, size).text(), file.slice(-size).text()]);

    return parts.some(text => text.includes('/Encrypt'));
}

function newItem(file) {
    const item = { file, password: '', askPassword: Boolean(tool.passwordOpen) };

    if (!isImage(file)) {
        looksProtected(file).then(found => {
            if (found && !item.askPassword) {
                item.askPassword = true;
                renderFiles();
            }
        });
    }

    return item;
}

// O que foi mostrado vale para a lista anterior.
function filesChanged() {
    hideResults();
    clearMessage();
    renderFiles();
}

/* ------------------------------------------------------------
 * Adicionar arquivos
 * ---------------------------------------------------------- */
function addFiles(selectedFiles) {
    if (!tool.list) {
        const file = selectedFiles[0];

        if (!file) {
            return;
        }

        if (!acceptedTypes().includes(file.type)) {
            showMessage(tool.wrongType ?? 'Escolha um arquivo PDF.', 'error');
            return;
        }

        files = [newItem(file)];
        filesChanged();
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
            files.push(newItem(file));
        }
    }

    filesChanged();

    if (skipped > 0) {
        showMessage(tool.skipped, 'error');
    }
}

function moveFile(from, to) {
    if (to < 0 || to >= files.length || from === to) {
        return;
    }

    const [moved] = files.splice(from, 1);
    files.splice(to, 0, moved);
    filesChanged();
}

/* ------------------------------------------------------------
 * Renderização da lista
 * ---------------------------------------------------------- */
function element(tag, className, text) {
    const node = document.createElement(tag);

    node.className = className;

    if (text !== undefined) {
        node.textContent = text; // textContent evita injeção de HTML no nome do arquivo.
    }

    return node;
}

function iconButton(className, symbol, label, action, disabled = false) {
    const button = element('button', 'icon ' + className, symbol);

    button.type = 'button';
    button.title = label;
    button.setAttribute('aria-label', label);
    button.disabled = disabled;
    button.addEventListener('click', action);

    return button;
}

function fileItem(item, index) {
    const row = element('li', 'file-item');
    const name = element('span', 'file-name', item.file.name);
    const info = element('div', 'file-info');
    const controls = element('div', 'file-controls');
    const sortable = tool.list && files.length > 1;
    const withPassword = tool.passwords && !isImage(item.file);

    name.title = item.file.name;
    info.append(name, element('span', 'file-size', formatSize(item.file.size)));

    if (sortable) {
        row.appendChild(element('span', 'position', String(index + 1)));
        controls.append(
            iconButton('up', '↑', `Subir ${item.file.name}`, () => moveFile(index, index - 1), index === 0),
            iconButton('down', '↓', `Descer ${item.file.name}`, () => moveFile(index, index + 1), index === files.length - 1)
        );
    }

    controls.appendChild(iconButton('remove', '×', `Remover ${item.file.name}`, () => {
        files.splice(index, 1);
        filesChanged();
    }));
    row.append(info, controls);

    if (withPassword && item.askPassword) {
        const input = element('input', 'password');

        input.type = 'password';
        input.placeholder = 'Senha do PDF';
        input.setAttribute('aria-label', `Senha de ${item.file.name}`);
        // Atribuição programática: a senha pode conter aspas.
        input.value = item.password;
        input.addEventListener('input', () => {
            item.password = input.value;
        });
        info.appendChild(input);
    } else if (withPassword) {
        const ask = element('button', 'link', 'Tem senha?');

        ask.type = 'button';
        ask.addEventListener('click', () => {
            item.askPassword = true;
            renderFiles();
            fileList.children[index].querySelector('.password').focus();
        });
        info.appendChild(ask);
    }

    if (sortable) {
        row.draggable = true;
        row.addEventListener('dragstart', event => {
            event.dataTransfer.setData('text/x-position', String(index));
            event.dataTransfer.effectAllowed = 'move';
            row.classList.add('dragging');
        });
        row.addEventListener('dragend', () => row.classList.remove('dragging'));
        row.addEventListener('dragover', event => event.preventDefault());
        row.addEventListener('drop', event => {
            const from = event.dataTransfer.getData('text/x-position');

            // Sem posição, é um arquivo vindo de fora: quem trata é a página.
            if (from !== '') {
                event.preventDefault();
                event.stopPropagation();
                moveFile(Number(from), index);
            }
        });
    }

    return row;
}

function renderFiles() {
    fileList.replaceChildren(...files.map(fileItem));
    updateLayout();
}

/* ------------------------------------------------------------
 * Destaques de "senha necessária"
 * ---------------------------------------------------------- */
function highlightPassword(indices) {
    const wanted = indices.length > 0 ? indices : [0];

    wanted.forEach(index => {
        if (files[index]) {
            files[index].askPassword = true;
        }
    });
    renderFiles();

    wanted.forEach(index => {
        fileList.children[index]?.classList.add('needs-password');
        fileList.children[index]?.querySelector('.password')?.classList.add('required');
    });
    fileList.querySelector('.needs-password .password')?.focus();
}

// Arquivos com outro problema (não é senha): só o destaque.
function highlightFiles(indices) {
    indices.forEach(index => fileList.children[index]?.classList.add('needs-password'));
}

function clearPasswordHighlights() {
    fileList.querySelectorAll('.needs-password, .required').forEach(node => {
        node.classList.remove('needs-password', 'required');
    });
}

/* ------------------------------------------------------------
 * Entrada: o seletor e o arrastar para qualquer ponto da página
 * ---------------------------------------------------------- */
fileInput.addEventListener('change', event => {
    addFiles(event.target.files);
    fileInput.value = '';
});

const carriesFiles = event => event.dataTransfer?.types.includes('Files');

document.addEventListener('dragover', event => {
    if (carriesFiles(event)) {
        event.preventDefault();
        dropzone.classList.add('dragover');
    }
});

document.addEventListener('dragleave', event => {
    if (!event.relatedTarget) {
        dropzone.classList.remove('dragover');
    }
});

// Soltar fora da área abriria o arquivo no lugar da tela, perdendo a lista.
document.addEventListener('drop', event => {
    dropzone.classList.remove('dragover');

    if (carriesFiles(event)) {
        event.preventDefault();
        addFiles(event.dataTransfer.files);
    }
});

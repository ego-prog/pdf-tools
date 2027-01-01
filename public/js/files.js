// Os arquivos escolhidos: entrada (clique e arrastar), lista ordenável e senhas.
const fileInput = byId('fileInput');
const dropzone = byId('dropzone');
const fileList = byId('fileList');
const singlePassword = byId('singlePassword');
const mergeButton = byId('mergeButton');

let files = [];
let tool = null; // a ferramenta aberta, de TOOLS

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

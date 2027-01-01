// O que todas as partes da tela usam.
const byId = id => document.getElementById(id);

const NO_SERVER = 'Não foi possível falar com o servidor. Verifique a conexão e tente novamente.';

const message = byId('message');

function showMessage(text, type) {
    message.textContent = text;
    message.className = 'message ' + type;
}

function clearMessage() {
    message.textContent = '';
    message.className = 'message';
}

// Entrega ao navegador um arquivo recebido do servidor.
function saveFile(blob, name) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

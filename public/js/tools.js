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
 * O que cada ferramenta tem de próprio. O restante da tela só lê daqui,
 * e os botões saem daqui, nesta ordem.
 *
 *   label      texto do botão da ferramenta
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
        label: 'Unir PDFs',
        list: true,
        minFiles: 2,
        fileField: 'pdf[]',
        passwords: true,
        maxSize: true,
        options: byId('mergeOptions'),
        fields: () => ({ page_size: byId('pageA4').checked ? 'a4' : 'original' }),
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
        label: 'Imagem para PDF',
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
        label: 'Compactar PDF',
        ...ONE_PDF,
        maxSize: true,
        options: byId('compressionOptions'),
        fields: () => ({ level: byId('compressionLevel').value }),
        button: 'Compactar PDF',
        progress: 'Compactando PDF...',
        success: 'PDF compactado com sucesso.',
    },
    remove_password: {
        label: 'Remover senha',
        ...ONE_PDF,
        title: 'Selecione um arquivo PDF protegido',
        button: 'Remover senha',
        progress: 'Removendo senha...',
        success: 'Senha removida com sucesso.',
    },
    rotate: {
        label: 'Girar páginas',
        ...ONE_PDF,
        options: byId('rotateOptions'),
        fields: () => ({ angle: byId('rotateAngle').value, pages: byId('rotatePages').value }),
        button: 'Girar páginas',
        progress: 'Girando páginas...',
        success: 'Páginas giradas com sucesso.',
    },
    split: {
        label: 'Separar páginas',
        ...ONE_PDF,
        maxSize: true,
        options: byId('splitOptions'),
        fields: () => ({ pages: byId('splitPages').value }),
        button: 'Separar páginas',
        progress: 'Separando páginas...',
        success: 'PDF criado com as páginas escolhidas.',
    },
    ocr: {
        label: 'PDF pesquisável',
        ...ONE_DOCUMENT,
        maxSize: true,
        button: 'Tornar pesquisável',
        progress: 'Reconhecendo o texto... leva alguns segundos por página.',
        success: 'PDF pesquisável criado.',
    },
    extract_text: {
        label: 'Extrair texto',
        ...ONE_DOCUMENT,
        button: 'Extrair texto',
        progress: 'Reconhecendo o texto... leva alguns segundos por página.',
        respond: async response => {
            showText(await response.json());
        },
    },
    info: {
        label: 'Informações',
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
        label: 'Assinar com meu token',
        ...ONE_PDF,
        text: 'Envie um PDF sem senha e sem assinatura. Você escolhe o lugar do carimbo e assina com o token do seu computador.',
        noPassword: true,
        button: 'Escolher o lugar do carimbo',
        progress: 'Abrindo o PDF...',
        run: file => window.pdfSign.open(file),
    },
};

const PDF = { types: ['application/pdf'], accept: 'application/pdf,.pdf' };
const IMAGE = { types: ['image/jpeg', 'image/png'], accept: 'image/jpeg,image/png,.jpg,.jpeg,.png' };

const ONE_PDF = { accepts: [PDF], passwords: true };

// PDF ou uma foto do documento: o que as ferramentas de texto recebem.
const ONE_DOCUMENT = {
    accepts: [PDF, IMAGE],
    passwords: true,
    wrongType: 'Escolha um PDF ou uma imagem JPG ou PNG.',
};

/* ------------------------------------------------------------
 * O que cada ferramenta tem de próprio. O restante da tela só lê daqui,
 * e os botões saem daqui, nesta ordem.
 *
 *   group      grupo em que o botão aparece
 *   label      texto do botão da ferramenta
 *   description  uma frase sobre o que ela faz
 *   list       lista ordenável de arquivos (senão, um arquivo só)
 *   minFiles   arquivos necessários para enviar
 *   fileField  nome do campo dos arquivos no envio
 *   passwords  senha nos PDFs
 *   maxSize    aceita tamanho máximo
 *   options    painel de opções próprias
 *   fields     campos próprios do envio
 *   missing    o que ainda falta preencher (texto), se faltar
 *   button     texto do botão de envio
 *   suffix     final do nome do arquivo baixado
 *   respond    o que fazer com a resposta (padrão: baixar o PDF)
 * ---------------------------------------------------------- */
const TOOLS = {
    merge: {
        group: 'Organizar',
        label: 'Unir PDFs',
        description: 'Junta vários PDFs e fotos (JPG ou PNG) num só arquivo.',
        list: true,
        minFiles: 2,
        fileField: 'pdf[]',
        passwords: true,
        maxSize: true,
        options: byId('mergeOptions'),
        fields: () => ({ page_size: byId('pageA4').checked ? 'a4' : 'original' }),
        accepts: [PDF, IMAGE],
        button: 'Unir PDFs',
        suffix: 'unido',
        progress: 'Unindo os arquivos...',
        success: 'PDF criado e baixado.',
        skipped: 'Só PDFs e imagens JPG ou PNG podem ser unidos; os demais foram ignorados.',
    },
    split: {
        group: 'Organizar',
        label: 'Separar páginas',
        description: 'Cria um PDF só com as páginas que você escolher.',
        ...ONE_PDF,
        maxSize: true,
        options: byId('splitOptions'),
        fields: () => ({ pages: byId('splitPages').value }),
        missing: () => (byId('splitPages').value.trim() === '' ? 'Informe as páginas a separar.' : ''),
        button: 'Separar páginas',
        suffix: 'paginas',
        progress: 'Separando páginas...',
        success: 'PDF com as páginas escolhidas criado e baixado.',
    },
    rotate: {
        group: 'Organizar',
        label: 'Girar páginas',
        description: 'Vira páginas que estão deitadas ou de cabeça para baixo.',
        ...ONE_PDF,
        options: byId('rotateOptions'),
        fields: () => ({ angle: byId('rotateAngle').value, pages: byId('rotatePages').value }),
        button: 'Girar páginas',
        suffix: 'girado',
        progress: 'Girando páginas...',
        success: 'Páginas giradas; o PDF foi baixado.',
    },
    image_to_pdf: {
        group: 'Organizar',
        label: 'Imagem para PDF',
        description: 'Cada foto JPG ou PNG vira uma página A4.',
        list: true,
        minFiles: 1,
        fileField: 'image[]',
        maxSize: true,
        accepts: [IMAGE],
        button: 'Converter em PDF',
        suffix: 'imagens',
        progress: 'Convertendo imagens...',
        success: 'PDF criado e baixado.',
        skipped: 'Só imagens JPG ou PNG podem ser convertidas; as demais foram ignoradas.',
    },
    compress: {
        group: 'Preparar',
        label: 'Compactar PDF',
        description: 'Diminui o tamanho do arquivo para caber no envio.',
        ...ONE_PDF,
        maxSize: true,
        options: byId('compressionOptions'),
        fields: () => ({ level: byId('compressionLevel').value }),
        button: 'Compactar PDF',
        suffix: 'compactado',
        progress: 'Compactando o PDF...',
        success: 'PDF compactado e baixado.',
    },
    remove_password: {
        group: 'Preparar',
        label: 'Remover senha',
        description: 'Gera uma cópia que abre sem senha. Você precisa saber a senha.',
        ...ONE_PDF,
        passwordOpen: true,
        button: 'Remover senha',
        suffix: 'sem-senha',
        progress: 'Removendo a senha...',
        success: 'Cópia sem senha baixada.',
    },
    sign: {
        group: 'Preparar',
        label: 'Assinar com meu token',
        description: 'Você escolhe o lugar do carimbo e assina com o token do seu computador. O PDF precisa estar sem senha e sem assinatura.',
        accepts: [PDF],
        button: 'Escolher o lugar do carimbo',
        progress: 'Abrindo o PDF...',
        run: file => window.pdfSign.open(file),
    },
    ocr: {
        group: 'Ler',
        label: 'PDF pesquisável',
        description: 'Reconhece o texto de um documento digitalizado, para poder buscar e copiar.',
        ...ONE_DOCUMENT,
        maxSize: true,
        button: 'Tornar pesquisável',
        suffix: 'pesquisavel',
        progress: 'Reconhecendo o texto... leva alguns segundos por página.',
        success: 'PDF pesquisável criado e baixado.',
    },
    extract_text: {
        group: 'Ler',
        label: 'Extrair texto',
        description: 'Mostra o texto do documento para copiar.',
        ...ONE_DOCUMENT,
        button: 'Extrair texto',
        progress: 'Reconhecendo o texto... leva alguns segundos por página.',
        respond: async response => {
            showText(await response.json());
        },
    },
    info: {
        group: 'Ler',
        label: 'Informações',
        description: 'Mostra páginas, tamanho, senha e assinaturas, sem alterar o arquivo.',
        ...ONE_PDF,
        button: 'Ver informações',
        progress: 'Lendo o PDF...',
        respond: async response => {
            showInfo(await response.json());
            clearMessage();
        },
    },
};

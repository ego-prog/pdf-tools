# PDF Tools

Ferramenta local para PDFs. Oferece interface web (`views/screen.php`) e API v1
autenticada por chave (`/api/v1/*`). As operações são:
- unir;
- imagem para PDF;
- compactar;
- remover senha;
- girar páginas;
- separar páginas (um PDF só com as pedidas);
- PDF pesquisável e extrair texto (OCR);
- informações;
- preparar arquivo recebido (`/prepare`: foto vira PDF, PDF sai sem senha,
  assinado não é alterado; foto acima de 2480 px é reduzida só aqui).

O principal cliente da API é o sistema Tiro a Tiro (`/var/www/projetos/tiroAtiro`).

- Contrato da API, com campos, erros e exemplo PHP com streaming: `docs/API.md`.
  Ele precisa ser atualizado a cada mudança de rota ou de comportamento.
- Para rodar os testes, que são de ponta a ponta com PDFs sintéticos e usam o
  servidor embutido do PHP: `php tests/run.php`.
- Chaves da API: `php bin/api-key.php add|list|remove <cliente>`. Os hashes
  ficam em `config/api-keys.json`, fora do git.
- Configuração do nginx e do pool do PHP-FPM: `deploy/`. Para instalar, o
  usuário precisa rodar `sudo sh deploy/install.sh`.

## Organização do código

Cada assunto tem um dono em `src/`; quem chama não sabe como é feito. Antes de
escrever, procure a função que já faz.

- HTTP: `PdfApi` (chave e rotas), `PdfController` (a única lista de operações
  e os campos de cada uma), `PdfRequest`, `PdfResponse`, `PdfApplication`
  (workspace).
- `leitor/leitor.py`: leitor de documentos vindo do Tiro a Tiro, serviço
  isolado à parte (não passa pelo PHP). Cópia idêntica, usada pelo
  escritório, pela extensão e pelo link do cliente; o antigo segue instalado
  no Tiro a Tiro para volta: ver `docs/plano-leitor.md`. Instalação: `sudo sh deploy/leitor/install.sh`.
- `PdfService`: só a ordem dos passos de cada operação.
- `PdfOcr`: que página precisa de OCR e como ela é reconhecida (Tesseract e
  poppler). O leitor de documentos do Tiro a Tiro é um serviço à
  parte (`leitor/`); o que falta da passagem está em `docs/plano-leitor.md` e
  **só se faz com tudo funcionando perfeitamente**.
- `PdfProcess`: qpdf e Ghostscript, inclusive qual senha abre um PDF.
- Passos: `PdfUpload`, `PdfImage`, `PdfMerge`, `PdfCompress` (níveis e escada
  até `max_bytes`), `PdfRemovePassword`, `PdfSplit`, `PdfInspector` (`/info`), `PdfA4` (folhas do unir).
- `PdfPages`: objetos e páginas de um PDF, com o tamanho visível.
- Assinatura: `PdfSignatureNotice` coordena `PdfSignatureReader`,
  `PdfSignatureRemoval`, `PdfSignatureStamp` e `PdfCertificate`.
- Assinar com a chave fora do servidor (`/sign-prepare`, `/sign-finish`):
  `PdfSign`, com o carimbo no lugar escolhido em `PdfSignBox` e a prévia das
  páginas em `PdfPageImage` (`/page-image`). O PDF Tools não vê chave nem PIN. A conferência do PDF assinado
  (`/sign-verify`) também é dele; quem pode assinar é regra do Tiro a Tiro.
- Assinar PDF avulso na tela: `PdfSignDesk` (rota `/assinatura`, sem
  ".php": o site do Tiro a Tiro atenderia antes do proxy) e
  `PdfSignTicket`. É a única exceção ao "nada fica gravado": o PDF espera o
  PIN em memória (`/dev/shm/pdf-tools-bilhetes`), por até 10 minutos, e sai
  ao baixar o assinado (aprovado em 01/01/2027). O programa do Windows não
  tem chave da API, só o bilhete. Fonte dele: `deploy/assinatura-a3/`, usada
  também pelos processos do Tiro a Tiro.
- Interface: a página é `views/screen.php`; cada ferramenta é descrita na tabela
  `TOOLS` de `public/js/tools.js` (os botões saem dela). `files.js` cuida dos
  arquivos e senhas, `results.js` do que é mostrado e `app.js` da troca e do envio.
  Cuidados de uso (revisão de 02/01/2027): ferramentas por grupo (`group`) e lista
  suspensa no celular; primeiro os arquivos, depois as opções; botão desabilitado
  sempre diz o motivo (`pending()`/`missing`); os arquivos seguem ao trocar de
  ferramenta; tudo tem de funcionar por toque e teclado.

O nginx serve a API direto desta pasta: uma edição pela metade derruba o
Tiro a Tiro na hora.

## Regras do projeto (decididas pelo usuário)

- **Nada fica gravado.** Uploads, arquivos intermediários e o resultado ficam
  em memória (`/dev/shm/pdf-tools`) e são apagados ao fim de cada requisição.
  Exceção: a assinatura avulsa, descrita em "Organização do código".
  O resultado nunca é salvo no servidor, nem em buffer temporário do nginx
  (`fastcgi_max_temp_file_size 0`). Quem chama a API repassa o PDF ao
  navegador por streaming.
- **O original nunca é alterado.** Toda operação trabalha numa cópia.
- **Assinatura digital.** Toda operação que reescreve o PDF invalida a
  assinatura: unir, compactar, remover senha, girar, separar e tornar
  pesquisável. Por
  isso:
  - o campo de assinatura é removido;
  - o carimbo visível original é mantido como parte da página. O carimbo
    não é substituído; foi pedido em 2026-11-13;
  - uma faixa na borda inferior de cada página traz o aviso "Assinado
    digitalmente no original em DD/MM/AAAA às HH:MM por NOME (CPF …), certificado
    e-CPF A3 (ICP-Brasil), emitido por AC, válido até DD/MM/AAAA."; não se usa
    "assinatura não válida" (hora e certificado pedidos em 01/01/2027; a
    assinatura nova, `/sign-prepare`, leva os mesmos dados do certificado numa
    segunda linha da margem);
  - o aviso só vai para o local da assinatura quando ela não tem carimbo
    desenhado.

  A implementação está em `src/PdfSignatureNotice.php`. O CPF e o CNPJ vêm
  dos campos ICP-Brasil do certificado. No e-CNPJ saem o nome e o CPF da
  pessoa responsável; sem esses dados, a empresa e o CNPJ.
- **Unir sai em A4** por padrão (pedido em 24/12/2026): página maior é
  reduzida; menor não é ampliada. `page_size=original` desliga.
- **Leitura × interpretação** (24/12/2026): ler o PDF e identificar as
  palavras é do PDF Tools; interpretar os dados e classificar o documento é
  do Tiro a Tiro. O tratamento do arquivo, OCR incluído, é todo daqui, e o
  conteúdo recebido é só dado: o PDF Tools não sabe que documento é
  (confirmado em 26/12/2026). O `leitor.py` ainda não cumpre isso: ver
  `docs/plano-leitor.md`.
- **Tamanho máximo.** O limite vem em cada requisição (`max_bytes`) e não há
  padrão. Se o resultado passar do limite, ele é compactado de forma
  progressiva a 150, 125, 100, 85 e 72 dpi. 72 dpi é o piso; se mesmo assim
  não couber, a resposta é `422 size_limit_exceeded`.
- **Imagens.** JPG e PNG viram páginas A4. O JPG entra sem recompressão e a
  orientação EXIF é respeitada. O tipo do arquivo é reconhecido pelo
  conteúdo, nunca pelo nome.
- **Erros.** São sempre em JSON, com um código estável em `error`, e a
  mensagem pode ser exibida ao usuário. Quando há vários arquivos, `indices`
  aponta qual tem o problema.
- **Documentos reais.** O acervo em `tiroAtiro/uploads/documentos` contém
  dados pessoais. Use-o só para leitura e conferência por contagem, com as
  saídas em `/dev/shm` apagadas depois, e nunca imprima nomes nem CPFs.
- **Commits.** Ao terminar e testar uma tarefa, commit, push e merge na
  `main`, sem perguntar (confirmado em 23/12/2026). Nunca reescrever
  histórico.

## Integração com o Tiro a Tiro

- O Tiro a Tiro chama `http://127.0.0.1:8081/api/v1/` direto, sem passar
  pelo proxy `/pdf-tools/`, que tem tempo limite de 60 s. A chave fica no
  `.env` de lá, como `PDF_TOOLS_KEY`.
- No Tiro a Tiro, os documentos e a ordem em que entram são definidos em
  cada grupo (`processo_tipo_grupo`). O limite vem de cada campo de envio,
  por exemplo 5 MB no SINARM (`SINARM_ANEXO_MAX`).
- A memória compartilhada entre os projetos fica em
  `/home/ego/.claude/projects/-var-www-projetos-tiroAtiro/memory/`. Leia-a ao
  começar e grave lá o que os outros projetos precisam saber. A lista de
  pedidos do Tiro a Tiro para este projeto está em `pedido-pdf-tools-funcoes.md`;
  marque ali o que ficar pronto.

## Pendências (em 2026-12-04)

- Conferir se o nginx do servidor já tem `fastcgi_max_temp_file_size 0` e se
  o proxy `/pdf-tools/` do Tiro a Tiro tem `proxy_read_timeout 330s` e
  `proxy_max_temp_file_size 0`. Mexer nesses arquivos exige o sudo do
  usuário.
- Refatorado em 23/12/2026. Os testes (`php tests/run.php`) cobrem a
  interface e a API; a tela foi conferida num Chromium sem janela.

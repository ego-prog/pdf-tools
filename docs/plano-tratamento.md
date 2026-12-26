# Plano: o tratamento dos arquivos recebidos pelo Tiro a Tiro é do PDF Tools

Pedido do usuário em 24/12/2026, **implementado em parte** (ver o fim deste arquivo).

| Assunto | Dono |
|---|---|
| Receber o PDF ou a imagem (upload manual, extensão, link do cliente) | Tiro a Tiro |
| Tratar ou converter em PDF | PDF Tools |
| Classificar e armazenar | Tiro a Tiro |

## Decidido

- **PDF assinado é guardado original**, sem nenhum tratamento (nem retirar a
  senha): reescrever invalida a assinatura. A cópia com o aviso só é gerada ao
  unir ou enviar.

## Como está hoje (conferido no código, 24/12/2026)

- Upload na ficha (`modules/documentos/_upload_post.php`) e cadastro por
  leitura (`leituraAnexarArquivos`): foto vira PDF pelo `includes/imagem_pdf.php`.
- Confirmação do que veio do cliente ou da extensão (`docRetornoConfirmar`):
  foto vira PDF e a senha é retirada pelo PDF Tools, **inclusive de assinado,
  o que contraria a decisão acima** (nenhum dos 812 PDFs guardados traz o
  aviso de cópia).
- Comprovantes, livro-caixa, protocolo, CR do clube, procuradores e identidade
  de terceiro: nas buscas, o arquivo é guardado como chega.

## Proposta

Uma função só no Tiro a Tiro, usada por todas as entradas, chama uma rota nova
do PDF Tools que reconhece o tipo, converte a foto, retira a senha (menos de
assinado), confere se abre e respeita o tamanho máximo.

Ordem: 1) criar a rota e igualar a conversão de foto; 2) upload na ficha;
3) confirmação; 4) demais entradas.

**Passos 1 e 2 feitos (24/12/2026):** rota `POST /prepare` (docs/API.md), usada
pelo upload na ficha e pela confirmação (`includes/arquivo_preparar.php`).

**Passo 4 feito (25/12/2026):** demais entradas. No recebimento: cadastro por
leitura, CR do clube, procurador, identidade de terceiro, livro-caixa e
protocolo (a foto vira PDF). Comprovante pelo link e GT da extensão: só na
confirmação, porque o que não foi conferido não passa por aqui. CR do clube,
livro-caixa e procurador não foram testados na tela.

## Antes de implementar

- O Tiro a Tiro reduz a foto a 2480 px; o `/image-to-pdf` a mantém inteira.
  Igualar, por causa do limite de 5 MB do SINARM.
- Espécies com `aceita_imagem` (ex.: Foto 3x4) continuam sem conversão.
- A decidir: com o PDF Tools fora do ar, recusar o envio ou guardar o original
  (proposto: guardar).
- Arquivo do cliente ainda não confirmado continua só no leitor isolado.
  Depois de confirmado, já passa hoje pelo PDF Tools.

## Arquivos com senha (decidido em 24/12/2026, não implementado)

1. O Tiro a Tiro descobre a senha (as combinações de CPF e nascimento de
   `pdfSenhasProvaveis`, ou digitada quando nenhuma serve) e a **guarda no
   documento, cifrada** com chave do servidor (o cofre do gov.br não serve: o
   servidor não abre o que guarda nele).
2. Ao unir, envia `password[i]` ao PDF Tools, que já desbloqueia antes de
   juntar. Hoje o Tiro a Tiro envia vazio.
3. **A senha vai escrita na margem**, junto do link do original assinado, pelo
   campo `notice[i]`. Só para assinados: os demais são guardados já sem senha.

Falta no PDF Tools: o arquivo único, que não passa pela união, e o
`/remove-password`, que não aceita texto de margem.

Aceito: quem recebe o PDF consegue abrir o original; a senha costuma ser
parte do CPF ou a data de nascimento.

## Feito em 24/12/2026 (Tiro a Tiro)

Regra do usuário: arquivo recebido é guardado **sem senha** (de abertura ou de
impressão); **assinado digitalmente não é alterado**. Vale nas entradas que
guardam arquivo (`pdfParaGuardar`, em `includes/pdf_senha.php`). O que vem do
cliente ou da extensão só é tratado na confirmação. Na união, o assinado
trancado vai com a senha, achada na hora entre as prováveis (não é guardada).
Se as senhas prováveis não abrem, a tela do escritório pede a senha; o link
público do cliente não pede.

Ainda aberto: a senha escrita na margem e o resto deste plano.

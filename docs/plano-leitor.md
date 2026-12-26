# Plano: o reconhecimento de texto passa do Tiro a Tiro para o PDF Tools

Pedido do usuário em 23/12/2026. **Regra: só migrar quando estiver
funcionando perfeitamente.** Até lá o leitor do Tiro a Tiro
(`tiroAtiro/deploy/leitor/leitor.py`) continua sendo o único em uso, e a
volta para ele tem de ser possível a qualquer momento.

## O que o leitor faz hoje

- Texto do PDF (`pdftotext`) e decisão de quando vale fazer OCR, com regras
  para RG e CRAF escaneados.
- Verificação da assinatura (`pdfsig`): íntegra, documento todo, quem
  assinou, ICP-Brasil.
- OCR a 400 dpi, nos modos 3 e 11, nas 3 primeiras páginas; passadas extras
  para fundo estampado.
- Leitura campo a campo por recorte: CNH da SENATRAN, CIN de SP e CRAF em
  papel.
- Arquivos de até 15 MB, PDF, JPG, PNG ou WebP.
- Dois serviços isolados do systemd, sem rede e com usuário descartável: um
  para o escritório e a extensão (porta 8765) e outro, por socket, para o
  que o cliente manda pelo link.

O Tiro a Tiro interpreta o resultado (`includes/leitura_*.php`).

## Divisão de responsabilidade

| Assunto | Dono depois da migração |
|---|---|
| Ler o arquivo: texto, OCR, tratamento da imagem, recortes, assinatura | PDF Tools |
| Entender o documento: tipo, campos, conferência, o que gravar | Tiro a Tiro |

Regra confirmada pelo usuário em 24/12/2026: **ler o PDF e identificar as
palavras é do PDF Tools; interpretar os dados para classificar o documento é
do Tiro a Tiro.**

O `leitor.py` ainda mistura um pouco as duas: ele reconhece RG, CRAF, CNH e
CIN para decidir que leitura extra fazer, e guarda onde fica cada campo no
cartão. No passo 6, esse conhecimento de cada documento (quais recortes, com
que nome) passa a ser informado pelo Tiro a Tiro, e o PDF Tools só lê. A forma está em
"A receita genérica", abaixo.

Reafirmada em 26/12/2026: o PDF Tools trata o arquivo recebido como **dado
puro**, sem saber que documento é. Isso vale também para a decisão de quando
fazer OCR, que no `leitor.py` usa regras de RG e CRAF.

Em 26/12/2026 o leitor ganhou duas coisas, sem saber que documento é: PDF de
que não sai texto nenhum é regravado pelo `qpdf` e lido de novo (tabela
interna danificada), e o cabeçalho `X-Resolucao` (200, 400 ou 600 dpi; padrão
400) deixa quem chama pedir outra resolução. O Tiro a Tiro pede 200 e 600
quando não reconhece o documento.

## A receita genérica (anotada em 26/12/2026, ainda não implementada)

O PDF Tools não precisa saber que documento é: precisa saber **onde olhar e
como tratar a imagem**. O Tiro a Tiro manda isso junto com o arquivo, no
mesmo pedido, como uma lista de receitas. O PDF Tools aplica as que casarem e
devolve o texto de cada região pelo nome recebido, sem entender o nome.

Cada receita diz:

| Parte | O que informa | De onde sai hoje |
|---|---|---|
| Condição | padrões que o texto da página tem de ter e não pode ter (embutido ou OCR) | `SENATRAN`, `REGISTRO GERAL - CPF`, CRAF sem `SISGCORP` |
| Divisão | a página inteira, ou metades quando é larga (duas faces lado a lado) | CRAF |
| Posição fixa | caixas numa largura de referência, proporcionais a qualquer resolução | `CNH_CAIXAS`, `CIN_CAIXAS` |
| Posição por palavra | palavra impressa a achar e a caixa relativa a ela, em alturas da palavra | `CRAF_ROTULOS` |
| Posição entre palavras | caixa a meio caminho de duas outras, quando a palavra não é lida | calibre do CRAF |
| Tratamento | resolução, canal de cor, níveis (em variantes), ampliação, idioma, modo e caracteres permitidos | `_recorte_ler`, `craf_papel_campos` |
| Escolha | formato esperado (expressão regular), para ficar com a melhor variante | `_cin_nota` |

Exemplo da forma (o formato definitivo se decide ao implementar):

```json
{"receitas": [{
  "nome": "r1",
  "se": {"tem": ["SENATRAN"]},
  "largura_base": 909,
  "regioes": {"a": {"caixa": [233, 219, 320, 232], "caracteres": "0123456789.-"}}
}]}
```

Na resposta, `regioes.r1.a` substitui as chaves `cin`, `cnh_senatran` e
`craf_papel`.

Também saem do PDF Tools, porque dependem do documento:

- a decisão de fazer OCR pelas regras de RG e CRAF escaneados: passa a ser
  pela forma da página (imagem ou falta de texto), ou pedida na receita;
- as passadas extras quando há menos de duas datas: a condição para repetir
  também vem no pedido.

A prova é a mesma do passo 2: os campos que o Tiro a Tiro extrai do acervo
não podem piorar. CIN, CNH da SENATRAN e CRAF em papel são poucos no acervo
(cerca de 10 arquivos), então convém juntar mais amostras antes.

## Caminho proposto: mudar de casa sem reescrever

1. **Levar o `leitor.py` como está para o PDF Tools**, com os mesmos
   serviços isolados e a mesma resposta (`texto`, `ocr[].psm3…`, `cin`,
   `cnh_senatran`, `craf_papel`, `assinatura`). No Tiro a Tiro muda só o
   endereço. Instalar os serviços exige `sudo`.
2. **Comparar os dois** sobre o acervo, com o antigo ainda em uso: a mesma
   entrada nos dois, comparando o JSON e, o que mais importa, os campos que o
   Tiro a Tiro extrai dele. Só contagens, saídas em `/dev/shm` apagadas ao
   fim, sem imprimir nomes nem CPFs.
3. **Virar o leitor do escritório**, com o antigo ainda instalado.
4. **Virar o leitor do cliente** (socket isolado).
5. **Retirar o antigo** do Tiro a Tiro.
6. Só então melhorar: juntar o que se repete com `PdfOcr` e
   `PdfSignatureReader`, com a comparação do passo 2 como prova.

## Onde está (24/12/2026)

Passo 1 feito: o leitor do PDF Tools está instalado e **ainda não é usado
por ninguém**. Nos dois, pela porta, cinco arquivos sintéticos (PDF com texto,
assinado, digitalizado, JPG e PNG) deram a mesma resposta no mesmo tempo. O
socket isolado só foi conferido em `/saude`, pelo instalador.

Passo 2 feito (24/12/2026): os 826 arquivos do acervo (812 PDF, 14 JPG), pela
porta, deram **826 respostas idênticas** (todo o JSON, menos o tempo), nenhuma
recusa só no novo e o mesmo tempo (2719 s no novo, 2730 s no atual). Resposta
igual significa campos extraídos iguais. O isolamento das duas entradas novas
é igual ao das atuais (propriedades do systemd) e `/tmp` é em memória. Os
testes do Tiro a Tiro não chamam o serviço, então não entram na comparação.

Pouco exercitado no acervo: CIN (2 arquivos), CNH da SENATRAN (5), CRAF em
papel (3); nenhum PNG nem WebP. A leitura pelo socket isolado só dá para
provar na virada dele (passo 4).

Passo 3 feito (24/12/2026): o **escritório e a extensão usam o leitor do PDF
Tools** (`LEITOR_URL=http://127.0.0.1:8767` no `.env` do Tiro a Tiro). Para
voltar, é só repor a porta 8765; o antigo continua instalado. Três arquivos
sintéticos foram lidos pelo código do Tiro a Tiro. O cliente continua no
leitor antigo. A contagem das duas semanas sem voltar começa aqui.

| | Leitor do Tiro a Tiro (em uso) | Leitor do PDF Tools |
|---|---|---|
| Programa | `tiroAtiro/deploy/leitor/leitor.py` | `leitor/leitor.py` (cópia idêntica) |
| Escritório e extensão | `127.0.0.1:8765` | `127.0.0.1:8767` |
| Arquivo do cliente | `/run/tiro-leitor-quarentena.sock` | `/run/pdf-tools-leitor.sock` |
| Instalar | `deploy/leitor/instalar-*.sh` | `sudo sh deploy/leitor/install.sh` |

O token é o mesmo. Enquanto o cliente for lido pelo antigo, mudanças no
leitor são feitas lá, copiadas para cá (`php tests/run.php` falha se as cópias
divergirem) e **instaladas nos dois**: sem `sudo sh deploy/leitor/install.sh`
aqui, o escritório não recebe a mudança.

Passo 4 feito (25/12/2026): o **link do cliente usa o leitor do PDF Tools**
(`LEITOR_SOCKET_ISOLADO` em `includes/leitura_consolidar.php`). Antes da
virada, 5 arquivos sintéticos deram resposta idêntica nos dois sockets, como
`www-data`, e o novo atendeu 80 pedidos seguidos. Para voltar, repor
`/run/tiro-leitor-quarentena.sock`. A tabela acima é a de antes desta virada.

No mesmo dia o limite de 60 partidas por minuto derrubou o leitor novo durante
uma releitura do acervo; foi retirado dos dois leitores.

## O que "funcionando perfeitamente" quer dizer

Para passar do passo 2 ao 3:

- nenhum campo extraído diferente em todo o acervo (diferença explicada e
  melhor que a anterior conta como acerto);
- nenhum arquivo que o antigo lia e o novo recusa;
- tempo por documento não pior;
- testes de leitura do Tiro a Tiro passando contra o novo;
- isolamento conferido: sem rede, sem acesso a `/var/www` e `/home`, e um
  processo por arquivo;
- arquivos temporários em memória, como manda a regra do PDF Tools.

Do 4 ao 5: duas semanas de uso sem precisar voltar.

## O que não muda

Os arquivos do cliente continuam só no leitor isolado. Eles não passam pela
API nem pela tela do PDF Tools, que rodam com rede e como `www-data`.

## A decidir

- Mover o código em Python como está (proposto) ou reescrever em PHP já na
  mudança. Reescrever junta o código mais cedo, mas a comparação deixa de
  separar erro de tradução de diferença de ambiente.
- O prazo de observação antes de retirar o antigo (proposto: duas semanas).

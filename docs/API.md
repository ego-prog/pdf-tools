# PDF Tools — API v1

Mesmas operações da interface (unir, imagem para PDF, compactar, remover
senha, girar páginas, separar páginas, PDF pesquisável, extrair texto e
informações), para integração com outros sistemas, como o Tiro a Tiro.

## Endereço

| Origem | URL base |
|---|---|
| No próprio servidor (recomendado) | `http://127.0.0.1:8081/api/v1/` |
| Pelo proxy do Tiro a Tiro | `http://tiroserver.local/pdf-tools/api/v1/` |

Chame a API **a partir do servidor** (back-end), nunca do navegador:
a chave não pode ficar exposta no JavaScript.

## Autenticação

Toda requisição leva o cabeçalho:

```
Authorization: Bearer <chave>
```

Gerenciamento das chaves (no servidor, na pasta do projeto):

```bash
php bin/api-key.php add tiroatiro      # cria/substitui; mostra a chave uma única vez
php bin/api-key.php list
php bin/api-key.php remove tiroatiro   # revoga
```

As chaves ficam em `config/api-keys.json` (fora do git), apenas como
hash SHA-256. Sem nenhuma chave cadastrada, a API responde `503 api_disabled`.

## Rotas

Todas as operações recebem `multipart/form-data`.

### `GET /health`

Verifica a chave. Resposta: `{"status": "ok", "client": "tiroatiro"}`.

### `POST /merge`

Une os arquivos na ordem enviada (mínimo 2). Cada arquivo pode ser PDF ou
imagem JPG/PNG. A imagem entra como uma página, convertida como em
[`/image-to-pdf`](#post-image-to-pdf). O tipo é reconhecido pelo conteúdo,
não pelo nome nem pelo MIME.

| Campo | Tipo | |
|---|---|---|
| `pdf[]` | arquivo | um por arquivo (PDF, JPG ou PNG) |
| `password[]` | texto | opcional; na mesma posição do PDF correspondente (vazio se não houver; ignorado nas imagens e nos PDFs que abrem sem senha) |
| `max_bytes` | texto | opcional; tamanho máximo do resultado, em bytes. Sem ele, nada é compactado |
| `notice[]` | texto | opcional; na mesma posição do PDF. Se ele for assinado, este texto (até 300 caracteres) vai na faixa da borda no lugar do aviso padrão. Vazio = aviso padrão; ignorado nos arquivos sem assinatura |
| `page_size` | texto | opcional; `a4` (padrão) ou `original` |

**Páginas em A4.** Por padrão, todas as páginas do resultado são folhas A4, em
pé ou deitadas conforme cada uma. Página maior é reduzida para caber; menor
fica no tamanho original, centralizada. Texto e imagens continuam direto na
página, então leitores que reconhecem o texto de imagens (como o Chrome)
seguem funcionando. O conteúdo não é redesenhado (texto e
resolução são preservados). Num PDF assinado, a faixa do aviso é desenhada já
na proporção da redução, para continuar legível. Com `page_size=original`,
cada página mantém o seu tamanho.

**Tamanho máximo.** Se o PDF unido passar de `max_bytes`, ele é compactado
com resolução cada vez menor — 150, 125, 100, 85 e 72 dpi — até caber. 72 dpi
é o piso: se nem assim couber, a resposta é `422 size_limit_exceeded`, com
`max_bytes` e `smallest_bytes` (o menor tamanho alcançado). Um arquivo acima
do limite nunca é entregue.

**Assinaturas digitais.** Unir, compactar e remover senha reescrevem o PDF,
e a assinatura digital deixa de ser válida. Vale o mesmo tratamento nas
três operações. Por isso, em cada PDF assinado o campo de assinatura é
removido e entra um aviso, com data, nome e CPF (ou CNPJ) tirados da
própria assinatura e do certificado:

> Assinado digitalmente no original em 12/03/2026 às 10:15 por Fulano de Tal (CPF 123.456.789-01), certificado e-CPF A3 (ICP-Brasil), emitido por AC Exemplo, válido até 10/05/2028.

A hora é a informada na assinatura, no horário de Brasília. O que o PDF ou o
certificado não trazem fica de fora.

Com certificado e-CNPJ, saem o nome e o CPF da pessoa responsável, e não a
empresa e o CNPJ (vale também para `signatures` em `/info`). Se o certificado
não trouxer os dois dados do responsável, ficam a empresa e o CNPJ.

Partes que a assinatura não informa são omitidas. Com várias assinaturas:
"Assinado digitalmente no original: em 12/03/2026 por A (CPF …); em
13/03/2026 por B (CPF …)."

O carimbo original de cada assinatura visível é mantido, no mesmo lugar e
com a mesma aparência. Ele passa a ser parte da página, e não mais um campo
de assinatura. O aviso fica numa faixa acrescentada à borda inferior de
cada página do documento: a página cresce alguns milímetros e nada do
conteúdo é coberto. Só quando a assinatura visível não tem carimbo
desenhado, o que é raro, o aviso vai para o local dela, e a faixa sai.
O arquivo enviado não é alterado.

**Cabeçalhos da resposta:**

| Cabeçalho | Exemplo | |
|---|---|---|
| `X-Pdf-Signed-Documents` | `0,2` | posições (base 0) dos PDFs que tinham assinatura e receberam o aviso; vazio se nenhum |
| `X-Pdf-Compression-Dpi` | `100` | resolução usada para caber em `max_bytes`; ausente se não foi preciso compactar |

### `POST /image-to-pdf`

Converte uma ou mais imagens JPG ou PNG num PDF, uma página por imagem, na
ordem enviada.

| Campo | Tipo | |
|---|---|---|
| `image[]` | arquivo | uma por imagem (JPG ou PNG) |
| `max_bytes` | texto | opcional; igual ao do `/merge` |

**Como a imagem vira página:**
- A página é A4, deitada se a imagem for mais larga que alta e em pé nos
  demais casos.
- A imagem fica centralizada, no tamanho natural: a resolução gravada no
  arquivo, com mínimo de 150 dpi. Se não couber, é reduzida para caber
  dentro de margens de 10 mm. Nunca é ampliada além do tamanho natural.
- A orientação gravada pela câmera (EXIF) é aplicada, então a foto tirada
  com o celular de lado sai de pé.
- O JPG entra sem recompressão, sem perda de qualidade. O PNG entra sem
  perda; a parte transparente fica branca.

O cabeçalho `X-Pdf-Compression-Dpi` funciona como no `/merge`.

### `POST /prepare`

Trata um arquivo recebido, antes de guardar.

| Campo | Tipo | |
|---|---|---|
| `file` | arquivo | PDF, JPG ou PNG |
| `password[]` | texto | opcional; senhas a tentar (até 20) |
| `max_bytes` | texto | opcional; igual ao do `/merge` |

A resposta é sempre um PDF:

- **PDF assinado digitalmente:** volta byte a byte como foi enviado, mesmo com
  senha. Acima de `max_bytes`: `422 size_limit_exceeded`.
- **PDF com senha** (de abertura ou de impressão): sai sem ela. Se nenhuma das
  enviadas abrir: `422 password_required`.
- **PDF comum:** conferido se abre e devolvido sem alteração.
- **Foto:** como no `/image-to-pdf`, mas a maior que 2480 px no lado maior é
  reduzida (JPEG 85), para o arquivo não passar do limite dos portais.

### `POST /compress`

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | |
| `level` | texto | `baixa` (150 dpi), `media` (100 dpi, padrão) ou `alta` (72 dpi); ignorado quando há `max_bytes` |
| `password` | texto | opcional; só se o PDF exigir senha para abrir |
| `max_bytes` | texto | opcional; tamanho máximo do resultado, em bytes |

**Com `max_bytes`:**
- O PDF que já cabe no limite sai sem compactar. Só é removida a senha de
  abertura e, se o PDF for assinado, entra o aviso.
- O PDF que não cabe é compactado com a mesma escada do `/merge`, de 150 a
  72 dpi, até caber. A resolução usada vem em `X-Pdf-Compression-Dpi`.
- Se nem a 72 dpi couber, a resposta é `422 size_limit_exceeded`.

PDF assinado recebe o aviso e mantém o carimbo, como no `/merge`, antes de
ser compactado. O cabeçalho `X-Pdf-Signed-Documents` vale `0` nesse caso e
fica vazio nos demais.

### `POST /remove-password`

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | |
| `password` | texto | senha de abertura; dispensável se o PDF tiver apenas senha de proprietário (restrições de impressão/cópia) |

PDF assinado recebe o aviso e mantém o carimbo, como no `/merge`.
`X-Pdf-Signed-Documents` funciona como no `/compress`.

### `POST /rotate`

Gira páginas no sentido horário. O giro soma ao que a página já tinha.

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | |
| `angle` | texto | `90`, `180` ou `270`; `270` equivale a 90° no sentido anti-horário |
| `pages` | texto | opcional; páginas a girar, a partir de 1, como `1,3-5`. Vazio gira todas |
| `password` | texto | opcional; só para PDF que exige senha para abrir |

**O que acontece com senha e assinatura:**
- A senha do original é mantida no resultado.
- Se o PDF é assinado, ele recebe o aviso e mantém o carimbo, como no
  `/merge`, e sai sem senha. O aviso é aplicado depois do giro, para a
  faixa ficar embaixo na leitura.
- `X-Pdf-Signed-Documents` funciona como no `/compress`.

Página fora do documento, intervalo invertido ou formato inválido dão
`400 invalid_pages`. Quando a página está fora, a resposta traz também
`pages`, o total de páginas do PDF.

### `POST /page-image`

Imagem PNG de uma página, como o leitor de PDF a mostra (80 pontos por
polegada: 661 px de largura numa A4). Serve para escolher onde vai o carimbo
da assinatura.

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | sem senha para abrir |
| `page` | número | a partir de 1 (padrão 1) |

O cabeçalho `X-Pdf-Pages` traz o total de páginas.

### `POST /sign-prepare` e `POST /sign-finish`

Assinatura digital com a chave **fora** do servidor (token A3): o PDF Tools
nunca vê a chave nem o PIN, e não guarda nada entre as duas chamadas.

1. `/sign-prepare` devolve o PDF pronto para assinar: páginas reduzidas, sem
   mudar o tamanho da folha, o `text` deitado na margem direita e o espaço da
   assinatura reservado.

   | Campo | Tipo | |
   |---|---|---|
   | `pdf` | arquivo | sem senha para abrir e sem assinatura |
   | `text` | texto | linha escrita na margem de todas as páginas (até 200) |
   | `name` | texto | nome de quem assina |
   | `certificate` | texto | opcional: o certificado de quem vai assinar (DER em base64). Acrescenta uma segunda linha na margem com o tipo (e-CPF/e-CNPJ, A1 a A4), a autoridade certificadora e a validade |
   | `stamp_page`, `stamp_x`, `stamp_y` | números | opcionais: selo (200 × 44 pontos, no padrão do gov.br: marca "ICP-Brasil" em destaque e a certificadora embaixo, à esquerda, sem o tipo A1/A3; título, nome, data e onde verificar à direita, sem moldura) no lugar escolhido, em vez do texto na margem. Página a partir de 1; `x` e `y` são o canto superior esquerdo, em fração de 0 a 1 da página como ela é vista |

   Com o carimbo, as páginas não são reduzidas, o desenho é a aparência do
   próprio campo de assinatura e `text` é
   dispensado. O carimbo é puxado para dentro da folha se passar da borda.

2. Quem chama obtém a assinatura: CMS destacado (PAdES, SHA-256) sobre o
   arquivo nos intervalos do `/ByteRange`, com até 32768 bytes.

3. `/sign-finish` encaixa e devolve o PDF assinado, depois de conferir com o
   `pdfsig` que a assinatura é válida e cobre o documento inteiro. Não valida a
   cadeia do certificado.

   | Campo | Tipo | |
   |---|---|---|
   | `pdf` | arquivo | o devolvido pelo `/sign-prepare`, sem alteração |
   | `signature` | texto | o CMS em base64 |

Erros: `400 already_signed`, `400 invalid_request`, `400 invalid_signature`.

### `POST /sign-verify`

Confere um PDF assinado fora daqui ou devolvido pelo `/sign-finish`, sem
alterar nada: exatamente uma assinatura, sobre o arquivo inteiro e íntegra.

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | o PDF assinado |

```json
{"signer": "FULANO DE TAL", "issuer_organizations": ["ICP-Brasil"]}
```

`signer` é o nome do certificado, sem o CPF. **Não valida a cadeia até a
raiz**: `issuer_organizations` é o que o certificado declara, e exigir que seja
da ICP-Brasil, ou outra regra, é de quem chama. A prova completa é no
validar.iti.gov.br.

Erro: `400 invalid_signature`, com o motivo em `message`.

### `POST /split`

Separa páginas: devolve **um** PDF só com as pedidas. Para separar vários
documentos do mesmo arquivo, faça uma chamada para cada um.

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | |
| `pages` | texto | obrigatório; páginas a separar, a partir de 1, como `1,3-5`. Saem na ordem escrita |
| `password` | texto | opcional; só para PDF que exige senha para abrir |
| `max_bytes` | texto | opcional; igual ao do `/compress` |

- O resultado leva só o conteúdo das páginas pedidas. O giro de cada uma é
  mantido; marcadores (sumário) do original não vão.
- O PDF sai sem senha.
- PDF assinado recebe o aviso e mantém o carimbo, como no `/merge`. O aviso
  vai em todas as páginas separadas, mesmo que a da assinatura fique de fora.
  `X-Pdf-Signed-Documents` funciona como no `/compress`.

`pages` vazio ou inválido e página fora do documento dão `400 invalid_pages`,
como no `/rotate`.

### `POST /ocr`

Devolve o PDF **pesquisável**: o texto reconhecido é posto, invisível, sobre
as páginas digitalizadas, sem refazer o conteúdo delas. Dá para buscar,
selecionar e copiar.

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | PDF, JPG ou PNG (a imagem vira uma página A4) |
| `password` | texto | opcional; só para PDF que exige senha para abrir |
| `max_bytes` | texto | opcional; igual ao do `/compress` |

- Página que já tem texto não passa pelo OCR. Passa a que não tem texto
  nenhum e a digitalizada: imagem em pelo menos metade dela e menos de 600
  caracteres.
- `X-Pdf-Ocr-Pages: 1,3` lista as páginas reconhecidas (a partir de 1);
  vazio quando nenhuma precisou.
- O PDF sai sem senha. PDF assinado recebe o aviso, como no `/compress`.

### `POST /extract-text`

Texto de cada página, sem gerar arquivo. Recebe `pdf` e `password`, como no
`/ocr`, e dois campos opcionais:

| Campo | Padrão | Com `0` |
|---|---|---|
| `ocr` | reconhece as páginas digitalizadas | devolve só o texto que o PDF já traz (rápido e sem limite de páginas) |
| `layout` | mantém a posição na página (colunas lado a lado) | devolve na ordem de leitura |

```json
{"pages": 2, "ocr_pages": [2], "text": ["texto da página 1", "texto da página 2"]}
```

`ocr_pages` diz quais páginas foram lidas da imagem (a partir de 1): nelas o
texto pode ter erros e deve ser conferido.

**Limites das duas rotas:** 40 páginas para reconhecer por vez
(`422 too_many_pages`) e 270 s no total (`504 timeout`). Uma página cheia
leva cerca de 6 s; ajuste o tempo limite de quem chama.

### `POST /info`

Lê um PDF sem gerar arquivo e responde em JSON. Serve para avisar antes de
enviar aos portais: quantas páginas, o tamanho, se há senha e se é
assinado.

| Campo | Tipo | |
|---|---|---|
| `pdf` | arquivo | |
| `password` | texto | opcional; só para PDF que exige senha para abrir |

```json
{
  "bytes": 482113,
  "pages": 2,
  "encrypted": false,
  "password_required": false,
  "permissions": null,
  "signed": true,
  "signatures": [
    {"name": "Fulano de Tal", "document": "CPF 123.456.789-01", "date": "2026-03-12", "visible": true}
  ]
}
```

| Campo | |
|---|---|
| `bytes` | tamanho do arquivo |
| `pages` | número de páginas |
| `encrypted` | tem criptografia: senha de abertura ou só de proprietário |
| `password_required` | exige senha para abrir |
| `permissions` | só em PDF criptografado: `print`, `copy`, `modify`, `annotate`, `forms` e `assemble`, cada um `true` (permitido) ou `false` (bloqueado) |
| `signed` | tem assinatura digital |
| `signatures` | as assinaturas, com os mesmos dados do aviso: `name`, `document` (`CPF …`, `CNPJ …` ou vazio), `date` (AAAA-MM-DD ou vazio) e `visible` (tem carimbo visível na página) |

Quando o PDF exige senha e ela não foi enviada, a resposta é `200` com
`bytes`, `encrypted` e `password_required`; os demais campos vêm `null`. A
senha errada dá `422 invalid_password`.

## Respostas

**Sucesso:** `200`, com `Content-Type: application/pdf` e o PDF no corpo.
As exceções são o `/info` e o `/extract-text`, que respondem em JSON.

**Erro:** sempre JSON, com um código estável em `error`:

```json
{"error": "invalid_password", "message": "A senha informada está incorreta.", "indices": [1]}
```

`message` pode ser exibida ao usuário. `indices`, quando presente, aponta
as posições dos arquivos com problema (base 0, na ordem de `pdf[]` ou
`image[]`).

| HTTP | `error` | Significado |
|---|---|---|
| 400 | `invalid_request` | campo ausente ou com tipo errado, número de arquivos inválido, nível inválido |
| 400 | `invalid_pdf` | o arquivo enviado não é PDF (compress, remove-password, rotate, split, info) |
| 400 | `invalid_file` | no merge, ocr e extract-text, arquivo que não é PDF, JPG nem PNG (`indices` quando há vários) |
| 400 | `invalid_image` | no image-to-pdf, arquivo que não é JPG nem PNG (`indices` quando há vários) |
| 400 | `upload_failed` | falha no envio do arquivo |
| 400 | `no_password` | remove-password em PDF sem criptografia |
| 400 | `invalid_pages` | páginas inválidas no rotate ou no split (`pages` = total do PDF, quando fora do documento) |
| 401 | `unauthorized` | chave ausente ou inválida |
| 404 | `not_found` | rota inexistente |
| 405 | `method_not_allowed` | método HTTP errado |
| 413 | `file_too_large` | arquivo acima de 100 MB ou requisição acima do limite do servidor |
| 422 | `password_required` | PDF exige senha e nenhuma foi enviada (`indices`) |
| 422 | `invalid_password` | senha incorreta (`indices`) |
| 422 | `invalid_pdf` | PDF corrompido ou ilegível (`indices`) |
| 422 | `invalid_image` | imagem corrompida ou ilegível (`indices` quando há vários) |
| 422 | `image_too_large` | imagem com pixels demais para converter (`indices` quando há vários) |
| 422 | `too_many_pages` | ocr ou extract-text com mais de 40 páginas para reconhecer (`pages`, `max_pages`) |
| 422 | `size_limit_exceeded` | resultado do merge, image-to-pdf, ocr, compress ou split não coube em `max_bytes` nem a 72 dpi (`max_bytes`, `smallest_bytes`) |
| 500 | `internal_error` | erro inesperado (detalhes só no log do servidor) |
| 503 | `api_disabled` | nenhuma chave de API cadastrada |
| 504 | `timeout` | processamento excedeu o tempo limite (120 s por padrão) |

## Limites

- 100 MB por arquivo; 110 MB por requisição; até 20 arquivos. Acima de 20, a
  resposta é `400 invalid_request` e nada é processado.
- Imagens até 200 megapixels; PNG com transparência ou entrelaçado, até 40 megapixels.
- Senhas não podem conter quebras de linha.

## Assinar PDF avulso (`/assinatura`, sem chave)

Não faz parte da API v1: atende a tela do PDF Tools e o programa de assinatura
do computador. O PDF espera em memória por até 10 minutos, identificado por um
bilhete aleatório.

A tela usa `POST` com `acao` = `abrir` (`pdf`), e, com o `bilhete`, `pagina`
(`pagina`), `lugar` (`stamp_page`, `stamp_x`, `stamp_y`), `situacao`, `baixar`
(apaga o pedido) e `cancelar`.

O programa manda o bilhete em `X-Assinatura-Token`, como no Tiro a Tiro:
`GET acao=dados` e `acao=pdf`; `POST acao=preparar` (`{"nome", "certificado"}`)
e `acao=fechar` (CMS em DER). Erros vêm no campo `erro`.

O programa é aberto por `tiroassinar://avulso/<http|https>/<bilhete>`.

## Nada fica gravado

Uploads, arquivos intermediários e o resultado ficam num diretório em
memória (`/dev/shm/pdf-tools`) e são apagados ao fim de cada requisição. O
nginx do PDF Tools não grava a resposta em arquivo temporário
(`fastcgi_max_temp_file_size 0`).

Quem chama a API deve manter a mesma regra: repassar o PDF ao navegador
conforme ele chega, sem salvar em arquivo nem acumular em memória, como no
exemplo abaixo.

## Exemplos

### curl

```bash
curl -f -o unido.pdf \
  -H "Authorization: Bearer $PDF_TOOLS_KEY" \
  -F "pdf[]=@a.pdf" -F "password[]=" \
  -F "pdf[]=@b.pdf" -F "password[]=senha-do-b" \
  http://127.0.0.1:8081/api/v1/merge
```

### PHP (Tiro a Tiro)

Une os documentos e envia o PDF direto ao navegador, à medida que chega,
sem gravar em disco. A chave fica no `.env` (`PDF_TOOLS_KEY`), lida por
`$_ENV`, como as demais configurações do Tiro a Tiro.

```php
/**
 * @param string[] $arquivos caminhos dos PDFs ou imagens JPG/PNG, na ordem desejada
 */
function pdfToolsMergeParaNavegador(array $arquivos, ?int $maxBytes, string $nomeDownload): void
{
    $campos = [];

    foreach (array_values($arquivos) as $i => $arquivo) {
        $campos["pdf[{$i}]"]      = new CURLFile($arquivo);
        $campos["password[{$i}]"] = '';
    }

    if ($maxBytes !== null) {
        $campos['max_bytes'] = (string) $maxBytes;
    }

    $status   = 0;
    $erroJson = '';

    $ch = curl_init('http://127.0.0.1:8081/api/v1/merge');

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $campos,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 330,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . ($_ENV['PDF_TOOLS_KEY'] ?? '')],

        // Status e cabeçalhos chegam antes do corpo.
        CURLOPT_HEADERFUNCTION => function ($ch, string $linha) use (&$status): int {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linha, $m)) {
                $status = (int) $m[1];
            }

            return strlen($linha);
        },

        // Sucesso: cada pedaço do PDF vai direto ao navegador.
        // Erro: o corpo é um JSON pequeno, guardado para a mensagem.
        CURLOPT_WRITEFUNCTION => function ($ch, string $pedaco) use (&$status, &$erroJson, $nomeDownload): int {
            if ($status !== 200) {
                $erroJson .= $pedaco;

                return strlen($pedaco);
            }

            if (!headers_sent()) {
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="' . $nomeDownload . '"');
                header('Cache-Control: no-store');
            }

            echo $pedaco;
            flush();

            return strlen($pedaco);
        },
    ]);

    // Sem buffer de saída do PHP (o guard.php usa ob_start).
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $ok = curl_exec($ch);
    curl_close($ch);

    if ($ok === false && $status === 0) {
        throw new RuntimeException('PDF Tools indisponível.');
    }

    if ($status !== 200) {
        $erro = json_decode($erroJson, true) ?? [];
        throw new RuntimeException($erro['message'] ?? "Erro HTTP {$status}");
    }
}
```

O nginx do Tiro a Tiro também precisa repassar sem arquivo temporário na
rota que chama essa função (`fastcgi_max_temp_file_size 0;`) e esperar o
tempo da compactação (`fastcgi_read_timeout 330s;`).

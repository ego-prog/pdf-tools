#!/usr/bin/env python3
"""
Leitor de documentos do Tiro a Tiro (serviço local, sem internet).

O PHP de produção não pode rodar programas (php.ini: exec/proc_open desativados),
então a leitura fica neste serviço, que só escuta em 127.0.0.1:
  - texto embutido do PDF ............ pdftotext -layout
  - assinatura digital do PDF ........ pdfsig (íntegro? quem assinou?)
  - OCR do que é imagem .............. pdftoppm 400 dpi cinza + tesseract (por), modos 3 e 11
  - fundo colorido (carteira da OAB) . se o OCR cinza não acha datas, mais uma passada no canal
                                       vermelho com limiar (ImageMagick): chaves psm3v e psm11v
  - foto de cartão na página ......... na mesma situação, mais uma passada com o fundo achatado (a imagem dividida
                                       por ela mesma borrada tira sombra e cor do papel e da mesa): chave psm3f
  - CNH digital em PDF (SENATRAN) .... o cartão tem lugar fixo na página: cada campo é recortado, ampliado e lido
                                       à parte (canal verde): chave cnh_senatran (as demais chaves seguem iguais)

POST /ler   corpo = bytes do arquivo; cabeçalhos X-Token e Content-Type
            (application/pdf, image/jpeg, image/png, image/webp)
GET  /saude responde {"ok": true} (para o sistema saber se o leitor está no ar)

Não guarda nada: cada arquivo vai para uma pasta temporária apagada ao fim.
Configuração por variáveis de ambiente (ver tiro-leitor.service):
  LEITOR_TOKEN  obrigatório, o mesmo do .env do sistema
  LEITOR_PORTA  padrão 8765
Nos dois serviços instalados o systemd entrega o socket já aberto (LISTEN_FDS), o processo atende um pedido e sai, sem rede.
No socket de arquivo (tiro-leitor-quarentena) não há token (quem pode abrir o socket é quem está autorizado); na porta
local (tiro-leitor) o token continua obrigatório. Rodando à mão, sem LISTEN_FDS, abre a porta e fica no ar.
"""
import json
import os
import re
import socket
import subprocess
import sys
import tempfile
import time
from http.server import BaseHTTPRequestHandler, HTTPServer, ThreadingHTTPServer

TOKEN = os.environ.get('LEITOR_TOKEN', '')
PORTA = int(os.environ.get('LEITOR_PORTA', '8765'))
POR_SOCKET = os.environ.get('LISTEN_FDS') == '1'
TAMANHO_MAX = 15 * 1024 * 1024
PAGINAS_OCR = 3          # documentos de identidade e comprovantes cabem nisso
TEMPO_MAX = 90           # segundos por programa
TIPOS = {'application/pdf': 'pdf', 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp'}


def rodar(args, entrada=None):
    r = subprocess.run(args, input=entrada, capture_output=True, timeout=TEMPO_MAX)
    return r.stdout.decode('utf-8', 'replace')


def precisa_ocr(texto):
    """Sem texto útil embutido (scan, foto, RG digital) ou só os rótulos (CNH-e: os dados são imagem).
    Data por extenso também conta (certidão da OAB: "aos quatro dias do mês de novembro do ano de...")."""
    letras = len(re.findall(r'[A-Za-zÀ-ú]', texto))
    data = re.search(r'\b\d{2}/\d{2}/\d{4}\b', texto) or re.search(r'\b\d{1,2} de [A-Za-zç]+ de \d{4}\b|DO ANO DE', texto, re.I)
    return letras < 300 or not data or rg_escaneado(texto) or craf_papel_escaneado(texto)


def rg_escaneado(texto):
    """RG escaneado que já vem com o texto do próprio scanner (palavras grudadas, rótulos trocados): o OCR daqui lê melhor.
    Só o cartão tem, juntos e em pouco texto, o registro geral, a naturalidade e a assinatura do titular ou do diretor."""
    t = texto.upper()
    return len(t) < 6000 and all(re.search(p, t) for p in (r'REGISTRO\s*GERAL', r'NATURALIDADE', r'ASSINA[^\n]{0,8}DO\s*(TITULAR|DIRET)'))


def craf_papel_escaneado(texto):
    """CRAF impresso do Exército (o cartão de papel) fotografado ou escaneado, que já vem com o texto do próprio aplicativo
    (colunas embaralhadas, acentos trocados por "?", CPF colado no RG): o OCR daqui lê melhor. O CRAF eletrônico (SisGCorp,
    Polícia Federal, SINARM) tem texto de verdade e não passa por aqui."""
    t = texto.upper()
    return ('CERTIFICADO DE REGISTRO DE ARMA DE FOGO' in re.sub(r'\s+', ' ', t) and re.search(r'EX.RCITO', t) is not None
            and not re.search(r'SISGCORP|ASSINADO\s+ELETRONICAMENTE|SISFPC|POL.CIA\s+FEDERAL|SINARM|NOME\s+COMPLETO', t))


def assinatura(caminho):
    saida = rodar(['pdfsig', caminho])
    if 'Signature #1' not in saida:
        return {'assinado': False}
    nome = re.search(r'Signer Certificate Common Name: (.+)', saida)
    dn = re.search(r'Signer full Distinguished Name: (.+)', saida)
    quando = re.search(r'Signing Time: (.+)', saida)
    return {
        'assinado': True,
        'integro': 'Signature is Valid' in saida,
        'documento_todo': 'Total document signed' in saida,
        'signatario': nome.group(1).strip() if nome else None,
        'icp_brasil': bool(dn and 'O=ICP-Brasil' in dn.group(1)),
        'data': quando.group(1).strip() if quando else None,
    }


DATA = re.compile(r'\b\d{2}/\d{2}/\d{4}\b')


def ocr_imagem(caminho, colorida=None, menor=None):
    """OCR em cinza; se quase não sai data (fundo estampado em rosa/vermelho, como a carteira da OAB),
    repete no canal vermelho da imagem colorida, borrada de leve e com limiar, que apaga o fundo.
    colorida: função que devolve o caminho da versão colorida; menor: a da página em resolução média (só se precisar)."""
    r = {
        'psm3': rodar(['tesseract', caminho, '-', '-l', 'por', '--psm', '3']),
        'psm11': rodar(['tesseract', caminho, '-', '-l', 'por', '--psm', '11']),
    }
    if len(DATA.findall(r['psm3'] + r['psm11'])) < 2:
        fonte = colorida() if colorida else caminho
        limpa = os.path.join(os.path.dirname(caminho), 'v-' + os.path.basename(caminho) + '.png')
        if fonte:
            rodar(['convert', fonte, '-channel', 'R', '-separate', '-blur', '0x1', '-threshold', '45%', limpa])
        if os.path.exists(limpa):
            r['psm3v'] = rodar(['tesseract', limpa, '-', '-l', 'por', '--psm', '3'])
            r['psm11v'] = rodar(['tesseract', limpa, '-', '-l', 'por', '--psm', '11'])
        plana = os.path.join(os.path.dirname(caminho), 'f-' + os.path.basename(caminho) + '.png')
        rodar(['convert', caminho, '-colorspace', 'Gray', '(', '+clone', '-resize', '10%', '-blur', '0x3', '-resize', '1000%', ')',
               '-compose', 'Divide_Src', '-composite', '-level', '50%,95%', plana])
        if os.path.exists(plana):
            r['psm3f'] = rodar(['tesseract', plana, '-', '-l', 'por', '--psm', '3'])
        # fundo riscado de segurança (identidade de magistrado): mediana tira o risco; em resolução alta o risco volta a atrapalhar
        lisa = os.path.join(os.path.dirname(caminho), 'm-' + os.path.basename(caminho) + '.png')
        media = menor() if menor else caminho
        if media:
            rodar(['convert', media, '-colorspace', 'Gray', '-resize', 'x2200>', '-median', '3', '-level', '30%,75%', lisa])
        if os.path.exists(lisa):
            r['psm3m'] = rodar(['tesseract', lisa, '-', '-l', 'por', '--psm', '3'])
    return r


# CRAF impresso (cartão de papel do Exército) fotografado: o OCR da página inteira erra o nº SIGMA e a marca (fundo estampado). Aqui cada
# campo é lido por recorte, logo abaixo do rótulo que o OCR achou. As duas faces costumam vir lado a lado na mesma foto: cada metade é
# lida à parte. Cada rótulo: (regex, início à esquerda e largura em alturas do rótulo, caracteres permitidos)
CRAF_ROTULOS = {
    'nome':       (r'^NOME$',            1.0, 42, None),
    'cpf':        (r'^CPF$',             1.0, 11, '0123456789.-'),
    'validade':   (r'^VALIDADE$',        1.0, 10, '0123456789/'),
    'tipo':       (r'^TIPO$',            1.0, 14, None),
    'marca':      (r'^MARCA$',           2.2, 15, None),
    'calibre':    (r'^CALIBRE$',         1.0, 14, None),
    'serie':      (r'^S[ÉE]RIE$',        1.2, 14, None),
    'sigma':      (r'^SIGMA$',           2.7, 14, '0123456789'),
    'expedicao':  (r'^EXPEDI[ÇC][ÃA]O$', 4.2, 10, '0123456789/'),
}


def craf_papel_campos(png):
    """Campos do CRAF impresso por recorte. Devolve {campo: texto} (campo ausente = não leu); o PHP confere os formatos."""
    pasta = os.path.dirname(png)
    larg, alt = (int(x) for x in rodar(['identify', '-format', '%w %h', png]).split())
    partes = [(0, larg)] if larg < alt * 1.6 else [(0, larg // 2), (larg // 2, larg - larg // 2)]
    campos, textos, ancoras = {}, [], {}
    for i, (x0, lg) in enumerate(partes):
        meia = os.path.join(pasta, 'cm%d.png' % i)
        rodar(['convert', png, '-crop', '%dx%d+%d+0' % (lg, alt, x0), '+repage', '-colorspace', 'Gray', '-normalize', meia])
        textos.append(rodar(['tesseract', meia, '-', '-l', 'por', '--psm', '6']))
        textos.append(rodar(['tesseract', meia, '-', '-l', 'por', '--psm', '4']))
        for linha in rodar(['tesseract', meia, '-', '-l', 'por', '--psm', '6', 'tsv']).splitlines()[1:]:
            c = linha.split('\t')
            if len(c) < 12 or not c[11].strip():
                continue
            palavra = re.sub(r'[^A-ZÉÇÃ]', '', c[11].upper())
            for nome, (rx, esq, larg_rot, lista) in CRAF_ROTULOS.items():
                if nome in campos or not re.match(rx, palavra):
                    continue
                esq_px, topo, lg_rot, h = int(c[6]), int(c[7]), int(c[8]), int(c[9])
                if h < 10:
                    continue
                ancoras[nome] = (i, esq_px, topo, h)
                caixa = '%dx%d+%d+%d' % (h * larg_rot, int(h * 2.1), max(0, esq_px - int(h * esq)), topo + h + 5)
                rec = os.path.join(pasta, 'cr-%s-%d.png' % (nome, i))
                rodar(['convert', meia, '-crop', caixa, '+repage', '-resize', '250%', '-normalize', '-bordercolor', 'white', '-border', '20', rec])
                args = ['tesseract', rec, '-', '-l', 'por', '--psm', '7'] + (['-c', 'tessedit_char_whitelist=' + lista] if lista else [])
                texto = ' '.join(rodar(args).split()).strip('|[] ')
                if texto:
                    campos[nome] = texto
    # o rótulo CALIBRE é fino e o OCR costuma perdê-lo: a linha dele fica no meio entre a do TIPO e a da SÉRIE
    if 'calibre' not in campos and 'tipo' in ancoras and 'serie' in ancoras and ancoras['tipo'][0] == ancoras['serie'][0]:
        i, esq_px, topo, h = ancoras['tipo']
        meio = topo + (ancoras['serie'][2] - topo) // 2
        meia = os.path.join(pasta, 'cm%d.png' % i)
        rec = os.path.join(pasta, 'cr-calibre.png')
        rodar(['convert', meia, '-crop', '%dx%d+%d+%d' % (h * 14, int(h * 2.1), max(0, esq_px - h), meio + h + 5), '+repage', '-resize', '250%', '-normalize',
               '-bordercolor', 'white', '-border', '20', rec])
        texto = ' '.join(rodar(['tesseract', rec, '-', '-l', 'por', '--psm', '7']).split()).strip('|[] ')
        if texto:
            campos['calibre'] = texto
    campos['_texto'] = '\n'.join(textos)
    return campos


# CNH digital (PDF da SENATRAN): o cartão ocupa sempre o mesmo lugar da página. Caixas em pixels de uma página de 909 de
# largura (x1, y1, x2, y2); valem para qualquer resolução porque a conta é proporcional à largura.
CNH_BASE = 909.0
CNH_CAIXAS = {
    'nome':       (108, 163, 330, 178, None),
    'rg':         (232, 191, 392, 205, None),
    'cpf':        (233, 219, 320, 232, '0123456789.-'),
    'nascimento': (330, 219, 392, 232, '0123456789/'),
    'pai':        (232, 243, 392, 258, None),
    'mae':        (232, 270, 392, 285, None),
    'registro':   (107, 342, 222, 356, '0123456789'),
    'validade':   (235, 342, 304, 356, '0123456789/'),
    'habilitacao': (314, 342, 392, 356, '0123456789/'),
    'local':      (108, 532, 304, 546, None),
    'emissao':    (315, 532, 392, 546, '0123456789/'),
}


# CIN (RG digital em PDF, modelo do Instituto de Identificação de SP): cartão como imagem no meio da página.
# Caixas em pixels de uma página de 3295 px de largura (400 dpi): (x1, y1, x2, y2, caracteres permitidos)
CIN_BASE = 3295.0
CIN_CAIXAS = {
    'nome':          (975, 1905, 1460, 1955, None),
    'cpf':           (975, 2080, 1265, 2135, '0123456789.-'),
    'nascimento':    (975, 2140, 1170, 2185, '0123456789/'),
    'naturalidade':  (975, 2200, 1165, 2245, None),
    'validade':      (1335, 2200, 1500, 2245, '0123456789/'),
    'filiacao1':     (2030, 1810, 2410, 1850, None),
    'filiacao2':     (2030, 1865, 2410, 1905, None),
    'orgao':         (2030, 1970, 2260, 2010, None),
    'local':         (2030, 2063, 2260, 2103, None),
    'emissao':       (2405, 2063, 2545, 2103, '0123456789/'),
}


def _recorte_ler(png, saida, lista, ajuste):
    """Um recorte do cartão: canal verde, ampliado, e lido numa linha (psm 7). Com lista de caracteres, só eles."""
    rodar(['convert', png, '-channel', 'G', '-separate', '-resize', '300%'] + ajuste
          + ['-sharpen', '0x1', '-bordercolor', 'white', '-border', '12', saida])
    if lista:
        return ' '.join(rodar(['tesseract', saida, '-', '-l', 'eng', '--psm', '7', '-c', 'tessedit_char_whitelist=' + lista]).split())
    return ' '.join(rodar(['tesseract', saida, '-', '-l', 'por', '--psm', '7']).split())


def cin_campos(png_colorido):
    """Lê os campos do cartão da CIN (RG digital em PDF) por recorte, como a CNH. Devolve {campo: texto}; o PHP confere os formatos."""
    saida = rodar(['identify', '-format', '%w', png_colorido]).strip()
    if not saida.isdigit():
        return {}
    k = int(saida) / CIN_BASE
    pasta = os.path.dirname(png_colorido)
    campos = {}
    for nome, (x1, y1, x2, y2, lista) in CIN_CAIXAS.items():
        rec = os.path.join(pasta, 'cin-%s.png' % nome)
        bruto = os.path.join(pasta, 'cin-%s-bruto.png' % nome)
        rodar(['convert', png_colorido, '-crop', '%dx%d+%d+%d' % (int((x2 - x1) * k), int((y2 - y1) * k), int(x1 * k), int(y1 * k)), '+repage', bruto])
        # o fundo do cartão atrapalha cada campo de um jeito: lê com dois ajustes e fica com o que tem a cara do campo
        lidos = [_recorte_ler(bruto, rec, lista, ajuste) for ajuste in (['-level', '40%,90%'], ['-normalize'])]
        texto = max(lidos, key=lambda t: _cin_nota(nome, t))
        if texto:
            campos[nome] = texto
    return campos


def _cin_nota(nome, texto):
    """Quanto a leitura parece o campo: formato exato (data, CPF) ou fração de letras maiúsculas (texto)."""
    if nome in ('nascimento', 'validade', 'emissao'):
        return 2 if re.fullmatch(r'\d{2}/\d{2}/\d{4}', texto) else 0
    if nome == 'cpf':
        return 2 if re.fullmatch(r'\d{3}\.\d{3}\.\d{3}-\d{2}', texto) else 0
    return sum(1 for c in texto if c.isupper() or c in " /-'") / len(texto) if texto else 0


def cnh_senatran(png_colorido):
    """Lê os campos do cartão da CNH digital (PDF da SENATRAN) por recorte. Devolve {campo: texto} (campo ausente = não leu).
    Só é chamada para PDF com SENATRAN no texto; o PHP confere os formatos e cai no OCR da página se algo não bater."""
    saida = rodar(['identify', '-format', '%w', png_colorido]).strip()
    if not saida.isdigit():
        return {}
    largura = int(saida)
    k = largura / CNH_BASE
    pasta = os.path.dirname(png_colorido)
    campos = {}
    for nome, (x1, y1, x2, y2, lista) in CNH_CAIXAS.items():
        x, y = int((x1 - 1) * k), int((y1 - 1) * k)
        w, h = int((x2 - x1 + 2) * k), int((y2 - y1 + 2) * k)
        rec = os.path.join(pasta, 'cnh-%s.png' % nome)
        bruto = os.path.join(pasta, 'cnh-%s-bruto.png' % nome)
        rodar(['convert', png_colorido, '-crop', '%dx%d+%d+%d' % (w, h, x, y), '+repage', bruto])
        texto = _recorte_ler(bruto, rec, lista, ['-level', '40%,90%'])
        if not texto:
            texto = _recorte_ler(bruto, rec, lista, ['-normalize'])
        if texto:
            campos[nome] = texto
    return campos


def sem_texto(res):
    """Nada legível saiu do arquivo: nem o texto embutido nem o OCR."""
    partes = [res['texto']] + [v for r in res['ocr'] for v in r.values()]
    return not re.search(r'[^\W_]', ''.join(partes))


def reparado(dados):
    """O PDF regravado pelo qpdf, que refaz a tabela interna de um arquivo danificado; None se não der."""
    with tempfile.TemporaryDirectory(prefix='leitor-') as pasta:
        entrada, saida = os.path.join(pasta, 'a.pdf'), os.path.join(pasta, 'b.pdf')
        with open(entrada, 'wb') as f:
            f.write(dados)
        rodar(['qpdf', entrada, saida])
        if not os.path.exists(saida):
            return None
        with open(saida, 'rb') as f:
            return f.read()


def resolucao(arq, dpi):
    """A resolução pedida vale para páginas até o tamanho ofício. Foto ou digitalização posta numa página enorme
    viraria uma imagem de dezenas de megapixels e a leitura estouraria o tempo: nela, sai como se fosse um A4."""
    info = rodar(['pdfinfo', '-f', '1', '-l', str(PAGINAS_OCR), arq])
    lado = max((float(n) for par in re.findall(r'size:\s+([\d.]+) x ([\d.]+)', info) for n in par), default=0)
    return dpi if lado <= 1008 else max(1, round(dpi * 842 / lado))


def ler(dados, tipo, dpi=400, reparar=True):
    inicio = time.time()
    ext = TIPOS[tipo]
    with tempfile.TemporaryDirectory(prefix='leitor-') as pasta:
        arq = os.path.join(pasta, 'doc.' + ext)
        with open(arq, 'wb') as f:
            f.write(dados)
        res = {'tipo_arquivo': ext, 'texto': '', 'ocr': [], 'assinatura': {'assinado': False}}
        if ext == 'pdf':
            res['texto'] = rodar(['pdftotext', '-layout', arq, '-'])
            res['assinatura'] = assinatura(arq)
            if precisa_ocr(res['texto']):
                efetiva = resolucao(arq, dpi)
                rodar(['pdftoppm', '-r', str(efetiva), '-gray', '-png', '-l', str(PAGINAS_OCR), arq, os.path.join(pasta, 'p')])
                for png in sorted(p for p in os.listdir(pasta) if p.startswith('p') and p.endswith('.png')):
                    pag = int(re.search(r'(\d+)\.png$', png).group(1))

                    def colorida(pag=pag):
                        base = os.path.join(pasta, 'c-%d' % pag)
                        rodar(['pdftoppm', '-r', str(efetiva), '-png', '-f', str(pag), '-l', str(pag), '-singlefile', arq, base])
                        return base + '.png' if os.path.exists(base + '.png') else None
                    def menor(pag=pag):
                        base = os.path.join(pasta, 'md-%d' % pag)
                        rodar(['pdftoppm', '-r', str(resolucao(arq, 200)), '-gray', '-png', '-f', str(pag), '-l', str(pag), '-singlefile', arq, base])
                        return base + '.png' if os.path.exists(base + '.png') else None
                    r = ocr_imagem(os.path.join(pasta, png), colorida, menor)
                    res['ocr'].append(r)
                    if pag == 1 and re.search(r'REGISTRO\s+GERAL\s*-\s*CPF', (r.get('psm3', '') + r.get('psm11', '')).upper()):
                        cor = colorida(pag)
                        if cor:
                            campos = cin_campos(cor)
                            if campos:
                                res['cin'] = campos
                    if pag == 1 and 'craf_papel' not in res and re.search(r'CERTIFICADO DE REGISTRO DE ARMA DE FOGO', re.sub(r'\s+', ' ', (r.get('psm3', '') + r.get('psm11', '')).upper())) \
                            and not re.search(r'SISGCORP|POL.CIA FEDERAL|SINARM', (res['texto'] + r.get('psm3', '')).upper()):
                        base = os.path.join(pasta, 'cc-%d' % pag)
                        rodar(['pdftoppm', '-r', str(resolucao(arq, 200)), '-png', '-f', str(pag), '-l', str(pag), '-singlefile', arq, base])
                        if os.path.exists(base + '.png'):
                            campos = craf_papel_campos(base + '.png')
                            if campos:
                                res['craf_papel'] = campos
                    if pag == 1 and 'SENATRAN' in res['texto'].upper():
                        cor = colorida(pag)
                        if cor:
                            campos = cnh_senatran(cor)
                            if campos:
                                res['cnh_senatran'] = campos
        else:
            res['ocr'].append(ocr_imagem(arq))
        if ext == 'pdf' and reparar and sem_texto(res):
            novo = reparado(dados)
            if novo:
                # a assinatura é a do arquivo como chegou
                outro = ler(novo, tipo, dpi, reparar=False)
                outro['assinatura'] = res['assinatura']
                res = outro
        res['ms'] = int((time.time() - inicio) * 1000)
        return res


class Tratador(BaseHTTPRequestHandler):
    def responder(self, codigo, corpo):
        dados = json.dumps(corpo, ensure_ascii=False).encode('utf-8')
        self.send_response(codigo)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(dados)))
        self.end_headers()
        self.wfile.write(dados)

    def autorizado(self):
        return getattr(self.server, 'sem_token', False) or TOKEN and self.headers.get('X-Token', '') == TOKEN

    def do_GET(self):
        if self.path == '/saude' and self.autorizado():
            return self.responder(200, {'ok': True})
        self.responder(404, {'erro': 'não encontrado'})

    def do_POST(self):
        if self.path != '/ler':
            return self.responder(404, {'erro': 'não encontrado'})
        if not self.autorizado():
            return self.responder(403, {'erro': 'token inválido'})
        tipo = (self.headers.get('Content-Type') or '').split(';')[0].strip()
        if tipo not in TIPOS:
            return self.responder(415, {'erro': 'envie PDF, JPG, PNG ou WebP'})
        tamanho = int(self.headers.get('Content-Length') or 0)
        if tamanho <= 0 or tamanho > TAMANHO_MAX:
            return self.responder(413, {'erro': 'arquivo vazio ou acima de 15 MB'})
        pedida = self.headers.get('X-Resolucao', '')
        dpi = int(pedida) if pedida in ('200', '400', '600') else 400
        try:
            self.responder(200, ler(self.rfile.read(tamanho), tipo, dpi))
        except subprocess.TimeoutExpired:
            self.responder(504, {'erro': 'a leitura demorou demais'})
        except Exception as e:  # noqa: BLE001 - devolve o erro ao sistema em vez de derrubar o serviço
            self.responder(500, {'erro': str(e)})

    def log_message(self, formato, *args):
        sys.stderr.write('%s %s\n' % (self.command, self.path))


class ServidorEntregue(HTTPServer):
    """Usa o socket local que o systemd entrega; no isolamento só a família AF_UNIX pode ser criada."""
    address_family = socket.AF_UNIX


if __name__ == '__main__':
    if POR_SOCKET:
        Tratador.timeout = 30   # cliente que não termina de mandar não prende o processo
        servidor = ServidorEntregue('', Tratador, bind_and_activate=False)
        servidor.socket = socket.socket(fileno=3)
        servidor.sem_token = servidor.socket.family == socket.AF_UNIX
        if not servidor.sem_token and not TOKEN:
            sys.exit('Defina LEITOR_TOKEN (o mesmo do .env do sistema).')
        servidor.handle_request()
        sys.exit(0)
    if not TOKEN:
        sys.exit('Defina LEITOR_TOKEN (o mesmo do .env do sistema).')
    ThreadingHTTPServer(('127.0.0.1', PORTA), Tratador).serve_forever()

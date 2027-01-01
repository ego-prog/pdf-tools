"""
Programa de assinatura do computador do usuário (token A3, Windows). Assina pedindo o PIN uma vez; a chave não sai do token.
Mantido no PDF Tools: atende os pedidos dos processos do Tiro a Tiro e os de PDF avulso da tela do PDF Tools.

  assinar.py --instalar          registra o link tiroassinar: usado pelo botão "Assinar com meu token" do Tiro a Tiro
  assinar.py tiroassinar://...   janela do pedido: busca o PDF, assina e devolve a quem pediu (api/assinatura.php do Tiro a Tiro
                                 ou, em tiroassinar://avulso/..., assinatura.php do PDF Tools)
  assinar.py                     assina PDFs escolhidos no computador (os originais não são alterados)

Empacotado em .exe (PyInstaller, docs/estudos/assinatura-a3.md), o computador não precisa de Python: abrir o .exe instala.
"""
import asyncio
import base64
import getpass
import hashlib
import io
import json
import os
import re
import shutil
import ssl
import sys
import tempfile
import time
import traceback
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
from datetime import datetime
from pathlib import Path
from tkinter import Tk, filedialog

import pkcs11
from asn1crypto import x509
from pkcs11 import Attribute, ObjectClass
from pypdf import PdfReader, PdfWriter, Transformation
from pyhanko.pdf_utils.incremental_writer import IncrementalPdfFileWriter
from pyhanko.pdf_utils.reader import PdfFileReader
from pyhanko.sign import signers
from pyhanko.sign.fields import SigSeedSubFilter
from pyhanko.sign.pkcs11 import PKCS11Signer
from reportlab.pdfgen import canvas

SAFESIGN = r"C:\Windows\System32\aetpkss1.dll"
# Fixo de propósito: o link só traz o código do pedido, para nenhuma outra página apontar o programa para outro servidor.
SERVIDOR = "{esquema}://tiroserver.local/api/assinatura.php"
SERVIDOR_AVULSO = "{esquema}://tiroserver.local/pdf-tools/assinatura.php"
# Certificado (público) da autoridade própria do tiroserver: o programa confia nele sem depender do Windows.
# Se o HTTPS do servidor for recriado (deploy/https_local.sh), trocar aqui e copiar o programa de novo.
CA_TIROSERVER = """-----BEGIN CERTIFICATE-----
MIIFXzCCA0egAwIBAgIUXuiq+7dMnjfX+UpCNpFwecMB6HIwDQYJKoZIhvcNAQEL
BQAwPzEUMBIGA1UECgwLVGlybyBhIFRpcm8xJzAlBgNVBAMMHlRpcm8gYSBUaXJv
IC0gYXV0b3JpZGFkZSBsb2NhbDAeFw0yNjExMzAyMjQ2NDdaFw0zNjExMjcyMjQ2
NDdaMD8xFDASBgNVBAoMC1Rpcm8gYSBUaXJvMScwJQYDVQQDDB5UaXJvIGEgVGly
byAtIGF1dG9yaWRhZGUgbG9jYWwwggIiMA0GCSqGSIb3DQEBAQUAA4ICDwAwggIK
AoICAQDJPEY3BM37KT/Hm+bs65rW+WrXh5iSgUPMJHvE4z6XNFMMvm85nh0dmbt/
/Z+eBY+6iTipLN32V8CP3EmJjHhTItsq4Gv4auyRL3pO2wI7diRQHJPHXbvrtvTH
Tz+Y+80pABfpLbwsS2J9HnF1NWeE8FmHLTgQd4Dxb9Fi6y4avLz5HefYN1yAJQEW
jVAWgg8VA1GWoEyJc9VZkE1+UWqMpC6Z2cL69X1sVE7YPqsZNP0tospguwpbt76w
gM/ALjs3dZ7OyZHiPD4qU9K0ShSvzV/LhR5uNDhzQ9eB195q0Cn5fV4dqMU6O5hF
MzomalQ0MjZkU1urPtwIaX6WHPsB7fXkO0x0OG7nx8llSbMo9FzX1JPvJkZEEvot
61/9y4lmBQ3074ern7DhFEI+6mSXcvBXK3lvYOns0M+swK0NjhLMteZici7y2y0n
d5p5BLjGrgJoy4+tezSpbl2eTUGGGIq2EL05TMbvjrTLpyL5BKALsc7YyLZiufsg
tmb4ugCNDgLz+UlLII84yDBr94TXSL5ShsoZMZ1a5Lcn0kndoqIjcWQhu8yZu1+G
0yrLFUvBBPKZE3W4+Qr+szenrXl7LPCoVKirn4mQHWVaZ1749zVpcU2FjPq0SuWz
fqFulz6VlvmkGfapbHbYpNKsB3OfCzW27mrDXUsMlof9ObeOdQIDAQABo1MwUTAd
BgNVHQ4EFgQUeMZYxtZ0TluItT0IYXwRObr65p4wHwYDVR0jBBgwFoAUeMZYxtZ0
TluItT0IYXwRObr65p4wDwYDVR0TAQH/BAUwAwEB/zANBgkqhkiG9w0BAQsFAAOC
AgEAhiD4jJKItF2OsqBE9NNlPBtk6yIJFJgxa3OCvGX9sIlDyNuogZ/gT7l8v56f
/WINmLOvqRHrNFmH+YnCRCLCyRC+k9CzTl4HTw8M/pT1xilKeJddWZHl0knSjXAa
3BlkLtdhl8ddCl/GZsuo2ZXsi0PsDqj2C3W90/A2P5v4UkMQ2AaymPmQTJEcFWv9
g6QClsxyNQ+d3wxhWyZnUBO9r1qFYPQEliICQQrTv3Jk1Q+3Qw51oAt0M5TA3fAD
kYuyvMe50igmmzzJfwIMMXjnkQ7meTAgbTtdnbMYCjAhZbOzpLXc6dhfRKF3fv8e
UkIvPkQD6pghStQA6dKwaXUZZIn4BJqFFaN8eJPJPoN97ogOShy6fqhGRcb25ry3
WQ4nSydLgZP1dY8GUt6zBCxqsRPlLTBxMlN2iQ/ziFAWe+vG48fmnkuWVkDhXPFq
HFl0P4QprnJjzesbEfm1i8O/X09ZUnVWKqK1LG+1P8Bq3WjFdy9m4cQs8cR605fU
arDItlfryz+nuvp4wUjXps63jTV+Fh5GXf8AISwklDR7SpjVzuE31t6eiHIjP8Vo
BRtFSPAaW7fjJhJhe+NGS8xtTTC/jaCu3yZNrzNhGsLlqh7LVXnTFDt/wLIvLWif
5vMxjmIaAI1n23ByqB5hVg2uHLgfIMUMtIVv7TrUKgEXMOY=
-----END CERTIFICATE-----
"""
LINK = re.compile(r"tiroassinar:(?://)?(avulso/)?(https?)/([0-9a-f]{64})/?")
MARGEM = 30  # pontos reservados à direita de cada página para o carimbo (a folha A4 tem 595 de largura)


def faixa(largura, altura, texto):
    """Uma página transparente com o carimbo deitado na margem direita, lido de baixo para cima."""
    saida = io.BytesIO()
    c = canvas.Canvas(saida, pagesize=(largura, altura))
    c.setLineWidth(0.5)
    c.line(largura - MARGEM + 4, 20, largura - MARGEM + 4, altura - 20)
    c.translate(largura - 11, altura / 2)
    c.rotate(90)
    corpo = 8.0
    while corpo > 4 and c.stringWidth(texto, "Helvetica", corpo) > altura - 40:
        corpo -= 0.5
    c.setFont("Helvetica", corpo)
    c.drawCentredString(0, 0, texto)
    c.save()
    return PdfReader(io.BytesIO(saida.getvalue())).pages[0]


def carimbar(pdf, nome, quando):
    """Reduz o conteúdo de cada página, sem mudar o tamanho da folha, e escreve o carimbo na faixa que sobra."""
    if PdfFileReader(io.BytesIO(pdf), strict=False).embedded_signatures:
        raise RuntimeError("o PDF já tem assinatura, e reduzir as páginas a invalidaria.")
    giradas = PdfWriter(clone_from=io.BytesIO(pdf))
    for pagina in giradas.pages:
        pagina.transfer_rotation_to_content()  # página "deitada por giro" passa a ser deitada de fato
    meio = io.BytesIO()
    giradas.write(meio)

    texto = f"Assinado digitalmente por {nome} em {quando:%d/%m/%Y %H:%M} - Confira em validar.iti.gov.br"
    nova = PdfWriter()
    for pagina in PdfReader(io.BytesIO(meio.getvalue())).pages:
        caixa = pagina.cropbox
        largura, altura = float(caixa.width), float(caixa.height)
        k = (largura - MARGEM) / largura
        folha = nova.add_blank_page(largura, altura)
        ajuste = Transformation().translate(-float(caixa.left), -float(caixa.bottom)).scale(k).translate(0, altura * (1 - k) / 2)
        folha.merge_transformed_page(pagina, ajuste)
        folha.merge_page(faixa(largura, altura, texto))
    saida = io.BytesIO()
    nova.write(saida)
    return saida.getvalue()


def assinar(pdf, assinante, nome):
    """O PDF carimbado e assinado. A assinatura vem por último e cobre o carimbo."""
    carimbado = carimbar(pdf, nome, datetime.now())
    dados = signers.PdfSignatureMetadata(
        field_name=f"AssinaturaA3_{time.time_ns()}",
        subfilter=SigSeedSubFilter.PADES,
        md_algorithm="sha256",
    )
    escritor = IncrementalPdfFileWriter(io.BytesIO(carimbado), strict=False)
    return signers.PdfSigner(dados, signer=assinante).sign_pdf(escritor).getvalue()


def assinar_resumo(preparado, assinante):
    """A assinatura do PDF que o servidor preparou. O token assina só o resumo do arquivo; quem monta o PDF é o sistema."""
    faixas = re.search(rb"/ByteRange \[0 (\d+) (\d+) (\d+)", preparado)
    if not faixas:
        raise RuntimeError("o PDF recebido do sistema não tem o espaço da assinatura.")
    fim, volta, resto = (int(n) for n in faixas.groups())
    resumo = hashlib.sha256(preparado[:fim] + preparado[volta:volta + resto]).digest()
    return asyncio.run(assinante.async_sign(resumo, "sha256", use_pades=True)).dump()


def escolher_arquivos():
    janela = Tk()
    janela.withdraw()
    janela.attributes("-topmost", True)
    nomes = filedialog.askopenfilenames(title="Escolha os PDFs para o teste", filetypes=[("PDF", "*.pdf")])
    janela.destroy()
    return [Path(n) for n in nomes]


def token_presente():
    """O SafeSign expõe vários leitores (slots): usa o que tem o token plugado."""
    slots = pkcs11.lib(SAFESIGN).get_slots(token_present=True)
    if len(slots) != 1:
        raise RuntimeError(f"Esperava um token plugado e achei {len(slots)}.")
    return slots[0].get_token()


def certificado_da_oab(sessao):
    """O CKA_ID, o nome e o certificado (DER) da OAB que tem chave privada no token."""
    chaves = {chave[Attribute.ID] for chave in sessao.get_objects({Attribute.CLASS: ObjectClass.PRIVATE_KEY})}
    for obj in sessao.get_objects({Attribute.CLASS: ObjectClass.CERTIFICATE}):
        cert = x509.Certificate.load(obj[Attribute.VALUE])
        if "OAB" in cert.issuer.human_friendly and obj[Attribute.ID] in chaves:
            nome = cert.subject.native.get("common_name", "").split(":")[0]  # sem o CPF
            return obj[Attribute.ID], nome, obj[Attribute.VALUE]
    raise RuntimeError("Não achei no token um certificado da OAB com chave privada.")


@contextmanager
def sessao_do_token(token, pin):
    """Abre o token com o PIN e entrega (assinante, nome). Uma tentativa só: PIN errado repetido bloqueia o token."""
    sessao = token.open(user_pin=pin)
    del pin
    try:
        ident, nome, certificado = certificado_da_oab(sessao)
        assinante = PKCS11Signer(sessao, cert_id=ident, key_id=ident)
        assinante.certificado_der = certificado  # vai ao sistema, que o escreve na margem
        yield assinante, nome
    finally:
        sessao.close()


@contextmanager
def token_aberto():
    """No console: pede o PIN e entrega (assinante, nome); None se o usuário cancelar."""
    token = token_presente()  # antes do PIN: sem token, nem pergunta
    pin = getpass.getpass("\nPIN do token (não aparece na tela; Enter em branco cancela): ")
    if not pin:
        print("Cancelado.")
        yield None
        return
    with sessao_do_token(token, pin) as aberto:
        del pin
        yield aberto


def pedir(base, token, acao="", corpo=None, tipo="application/json"):
    pedido = urllib.request.Request(base + (f"?acao={acao}" if acao else ""), data=corpo, headers={"X-Assinatura-Token": token})
    if corpo is not None:
        pedido.add_header("Content-Type", tipo)
    contexto = ssl.create_default_context()  # continua conferindo o certificado e o nome do servidor
    contexto.load_verify_locations(cadata=CA_TIROSERVER)
    try:
        with urllib.request.urlopen(pedido, timeout=340, context=contexto) as resposta:
            return resposta.read()
    except urllib.error.HTTPError as erro:
        try:
            mensagem = json.loads(erro.read())["erro"]
        except Exception:
            mensagem = f"o servidor respondeu {erro.code}"
        raise RuntimeError(mensagem) from None


def mensagem_de_erro(erro):
    """O que mostrar na janela. O detalhe técnico vai para um arquivo (sem o PIN: o rastro só traz as linhas do programa)."""
    tipo = type(erro).__name__
    if tipo == "PinIncorrect":
        return "PIN incorreto. Atenção: errar várias vezes bloqueia o token."
    if tipo == "PinLocked":
        return "O token está bloqueado por erro de PIN. Desbloqueie no SafeSign com o PUK."
    if tipo.startswith("Pin"):
        return "O token não aceitou esse PIN."
    if isinstance(erro, RuntimeError):
        return str(erro)
    registro = Path(tempfile.gettempdir()) / "assinatura-tiro-erro.txt"
    try:
        registro.write_text("".join(traceback.format_exception(erro)), encoding="utf-8")
    except OSError:
        pass
    if isinstance(erro, urllib.error.URLError):
        return f"Não consegui falar com o servidor: {erro.reason}"
    return f"{tipo}: {erro}\nDetalhes em {registro}"


class JanelaDoPedido:
    """A janela aberta pelo botão do sistema: mostra o processo, deixa conferir o PDF, pede o PIN e envia o assinado."""

    VERMELHO = "#c8102e"

    def __init__(self, raiz, link):
        from tkinter import ttk

        self.raiz = raiz
        self.pdf = None
        self.temporario = None
        self.assinando = False  # enquanto assina ou envia, não fecha nem assina de novo
        self.linha = ThreadPoolExecutor(max_workers=1)  # o token é sempre usado pela mesma linha de execução

        raiz.title("Assinatura - Tiro a Tiro")
        raiz.resizable(False, False)
        raiz.attributes("-topmost", True)
        raiz.protocol("WM_DELETE_WINDOW", self.fechar)
        raiz.bind("<Escape>", lambda _: self.fechar())
        ttk.Label(raiz, text="Assinar com meu token", font=("Segoe UI", 14, "bold"), foreground="white",
                  background=self.VERMELHO, padding=(20, 12)).pack(fill="x")
        corpo = ttk.Frame(raiz, padding=(20, 14, 20, 18))
        corpo.pack(fill="both")
        self.processo = ttk.Label(corpo, text="", font=("Segoe UI", 10), wraplength=420, justify="left")
        self.processo.pack(anchor="w")
        self.ver = ttk.Button(corpo, text="Abrir o PDF para conferir", command=self.abrir_pdf, state="disabled")
        self.ver.pack(anchor="w", pady=(10, 14))
        ttk.Label(corpo, text="PIN do token", font=("Segoe UI", 10, "bold")).pack(anchor="w")
        self.pin = ttk.Entry(corpo, show="\u2022", width=28, font=("Segoe UI", 12), state="disabled")
        self.pin.pack(anchor="w", pady=(2, 0))
        self.pin.bind("<Return>", lambda _: self.pedir_assinatura())
        self.aviso = ttk.Label(corpo, text="Buscando o PDF...", font=("Segoe UI", 10), wraplength=420, justify="left")
        self.aviso.pack(anchor="w", pady=(12, 12))
        botoes = ttk.Frame(corpo)
        botoes.pack(fill="x")
        self.cancelar = ttk.Button(botoes, text="Cancelar", command=self.fechar)
        self.cancelar.pack(side="right")
        self.botao = ttk.Button(botoes, text="Assinar", command=self.pedir_assinatura, state="disabled")
        self.botao.pack(side="right", padx=(0, 8))
        ttk.Frame(corpo, width=420, height=1).pack()  # largura fixa: a janela não muda de tamanho a cada aviso

        partes = LINK.fullmatch(link)
        if not partes:
            self.dizer("Link de assinatura inválido.", erro=True)
            return
        avulso, esquema, self.token = partes.groups()
        self.base = (SERVIDOR_AVULSO if avulso else SERVIDOR).format(esquema=esquema)
        self.em_paralelo(self.buscar, self.mostrar, lambda erro: self.dizer(mensagem_de_erro(erro), erro=True))

    def dizer(self, texto, erro=False, certo=False):
        self.aviso.configure(text=texto, foreground=self.VERMELHO if erro else "#157347" if certo else "black")

    def em_paralelo(self, tarefa, depois, falhou):
        """Roda a tarefa fora da janela (que continua respondendo) e devolve o resultado a ela."""
        futuro = self.linha.submit(tarefa)

        def olhar():
            if not futuro.done():
                self.raiz.after(100, olhar)
            elif futuro.exception() is not None:
                falhou(futuro.exception())
            else:
                depois(futuro.result())

        self.raiz.after(100, olhar)

    def buscar(self):
        dados = json.loads(pedir(self.base, self.token, "dados"))
        pdf = pedir(self.base, self.token, "pdf")
        return dados, pdf, len(PdfReader(io.BytesIO(pdf)).pages)

    def mostrar(self, resultado):
        dados, self.pdf, paginas = resultado
        pendencia = " (pendência)" if dados.get("pendencia") else ""
        if dados.get("avulso"):
            sobre = f"PDF avulso\n{dados.get('arquivo', '')}\n{paginas} página(s)"
        else:
            sobre = (f"{dados.get('cliente', '')}\n{dados.get('tipo', '')}\n"
                     f"Processo {dados['processo']}{pendencia}  -  {paginas} página(s)")
        self.processo.configure(text=sobre)
        fd, self.temporario = tempfile.mkstemp(prefix="conferir-antes-de-assinar-", suffix=".pdf")
        os.write(fd, self.pdf)
        os.close(fd)
        self.ver.configure(state="normal")
        self.liberar()
        self.dizer("Confira o PDF, digite o PIN e clique em Assinar.")
        self.abrir_pdf()

    def abrir_pdf(self):
        if self.temporario and hasattr(os, "startfile"):
            os.startfile(self.temporario)

    def liberar(self):
        self.assinando = False
        self.pin.configure(state="normal")
        self.botao.configure(state="normal")
        self.cancelar.configure(state="normal")
        self.pin.focus_set()

    def falhou_assinar(self, erro):
        self.liberar()
        self.dizer(mensagem_de_erro(erro), erro=True)

    def pedir_assinatura(self):
        if self.assinando or self.pdf is None:
            return
        pin = self.pin.get()
        if not pin:
            self.dizer("Digite o PIN do token.", erro=True)
            return
        self.pin.delete(0, "end")
        self.assinando = True
        for controle in (self.pin, self.botao, self.cancelar):
            controle.configure(state="disabled")
        self.dizer("Assinando...")

        def tarefa():
            with sessao_do_token(token_presente(), pin) as (assinante, nome):
                preparado = pedir(self.base, self.token, "preparar", json.dumps({"nome": nome, "certificado": base64.b64encode(assinante.certificado_der).decode()}).encode())
                if len(PdfReader(io.BytesIO(preparado)).pages) != len(PdfReader(io.BytesIO(self.pdf)).pages):
                    raise RuntimeError("o PDF mudou depois de conferido. Clique em Assinar de novo na tela do processo.")
                assinatura = assinar_resumo(preparado, assinante)
            return json.loads(pedir(self.base, self.token, "fechar", assinatura, "application/pkcs7-signature"))

        self.em_paralelo(tarefa, self.pronto, self.falhou_assinar)

    def pronto(self, resposta):
        self.assinando = False
        self.pdf = None  # o pedido é de uso único
        self.dizer(resposta.get("mensagem") or f"Pronto: assinado por {resposta['assinado_por']} e guardado no processo.", certo=True)
        self.cancelar.configure(text="Fechar", state="normal")
        self.cancelar.focus_set()

    def fechar(self):
        if self.assinando:
            return
        if self.temporario:
            try:
                os.remove(self.temporario)
            except OSError:
                pass  # o leitor de PDF ainda está com ele aberto
        self.linha.shutdown(wait=False, cancel_futures=True)
        self.raiz.destroy()


def janela_do_pedido(link):
    try:
        import ctypes

        ctypes.windll.shcore.SetProcessDpiAwareness(1)  # letras nítidas em tela ampliada
    except (ImportError, AttributeError, OSError):
        pass
    raiz = Tk()
    JanelaDoPedido(raiz, link)
    raiz.mainloop()


def assinar_arquivos():
    arquivos = escolher_arquivos()
    if not arquivos:
        print("Nenhum arquivo escolhido.")
        return

    print("Serão assinados:")
    for a in arquivos:
        print("  ", a.name)
    with token_aberto() as aberto:
        if aberto is None:
            return
        feitos = 0
        for origem in arquivos:
            destino = origem.with_name(origem.stem + "-assinado.pdf")
            vez = 2
            while destino.exists():  # nunca sobrescreve
                destino = origem.with_name(f"{origem.stem}-assinado-{vez}.pdf")
                vez += 1
            try:
                destino.write_bytes(assinar(origem.read_bytes(), *aberto))
                feitos += 1
                print(f"ASSINADO {destino.name}")
            except Exception as erro:
                print(f"FALHOU {origem.name}: {type(erro).__name__}: {erro}")
        print(f"\n{feitos} de {len(arquivos)} assinados, na mesma pasta dos originais.")


def registrar_link(programa):
    """Registra o link tiroassinar: só para o usuário do Windows que rodar (sem administrador)."""
    import winreg

    raiz = r"Software\Classes\tiroassinar"
    with winreg.CreateKey(winreg.HKEY_CURRENT_USER, raiz) as chave:
        winreg.SetValueEx(chave, "", 0, winreg.REG_SZ, "URL:Assinatura Tiro a Tiro")
        winreg.SetValueEx(chave, "URL Protocol", 0, winreg.REG_SZ, "")
    with winreg.CreateKey(winreg.HKEY_CURRENT_USER, raiz + r"\shell\open\command") as chave:
        winreg.SetValueEx(chave, "", 0, winreg.REG_SZ, f'{programa} "%1"')


INSTALADO = "Instalado. O botão \"Assinar com meu token\" do Tiro a Tiro já pode abrir este programa."


def instalar():
    """Rodando pelo Python."""
    sem_console = Path(sys.executable).with_name("pythonw.exe")  # só a janela, sem a tela preta
    python = sem_console if sem_console.exists() else Path(sys.executable)
    registrar_link(f'"{python}" "{Path(__file__).resolve()}"')
    print(INSTALADO)


def instalar_exe():
    """O .exe copia-se para um lugar fixo (pode ser apagado dos Downloads) e registra o link."""
    origem = Path(sys.executable).resolve()
    destino = Path(os.environ["LOCALAPPDATA"]) / "AssinarTiroATiro" / "AssinarTiroATiro.exe"
    destino.parent.mkdir(parents=True, exist_ok=True)
    if origem != destino.resolve():
        shutil.copy2(origem, destino)
    registrar_link(f'"{destino}"')
    texto = INSTALADO
    if not os.path.exists(SAFESIGN):
        texto += "\n\nAtenção: falta o SafeSign, o programa do token, neste computador."
    avisar_em_caixa(texto, 0x40)


def avisar_em_caixa(texto, icone=0x10):
    import ctypes

    ctypes.windll.user32.MessageBoxW(None, texto, "Assinatura - Tiro a Tiro", icone)


def no_console(tarefa):
    try:
        tarefa()
    except RuntimeError as erro:
        print(f"\n{erro}")
    except Exception:
        traceback.print_exc()
        print("\nNão tente de novo se o erro falar em PIN: mande a mensagem acima (ela não contém o PIN).")
        sys.exit(1)
    finally:
        input("\nEnter para fechar.")


def main():
    argumento = sys.argv[1] if len(sys.argv) > 1 else ""
    link = argumento not in ("", "--instalar")
    empacotado = getattr(sys, "frozen", False)  # rodando como .exe
    if not link and not empacotado:
        no_console(instalar if argumento else assinar_arquivos)
        return

    # sem console (pythonw ou .exe) não há onde escrever
    sys.stdout = sys.stdout or open(os.devnull, "w")
    sys.stderr = sys.stderr or open(os.devnull, "w")
    try:
        if link:
            janela_do_pedido(argumento)
        else:
            instalar_exe()
    except Exception as erro:
        avisar_em_caixa(mensagem_de_erro(erro))


if __name__ == "__main__":
    main()

#!/bin/sh
# Instala (ou atualiza) o leitor de documentos do PDF Tools: 127.0.0.1:8767 e /run/pdf-tools-leitor.sock.
#
#   sudo sh deploy/leitor/install.sh
#
# O leitor.py é copiado para fora do projeto: rodar de novo quando ele mudar.
# Não mexe no leitor do Tiro a Tiro (tiro-leitor*), que continua no ar.
set -eu

DIR=$(cd "$(dirname "$0")" && pwd)
LIB=/usr/local/lib/pdf-tools-leitor
UNITS=/etc/systemd/system
ENV=/etc/pdf-tools-leitor.env
SOCKETS="pdf-tools-leitor@porta.socket pdf-tools-leitor@isolado.socket"

if [ "$(id -u)" -ne 0 ]; then
    echo "Execute com sudo: sudo sh $0" >&2
    exit 1
fi

# 1. Token: o mesmo do leitor do Tiro a Tiro, para na virada mudar só o endereço
if [ ! -f "$ENV" ]; then
    if [ -f /etc/tiro-leitor.env ]; then
        install -m 600 /etc/tiro-leitor.env "$ENV"
    else
        (umask 077; printf 'LEITOR_TOKEN=%s\n' "$(openssl rand -hex 24)" > "$ENV")
    fi
fi

# 2. Programa e unidades
install -d -m 755 "$LIB" "$UNITS/pdf-tools-leitor@porta.service.d" "$UNITS/pdf-tools-leitor@isolado.service.d"
install -m 644 "$DIR/../../leitor/leitor.py" "$LIB/leitor.py"
for unit in "pdf-tools-leitor@.service" $SOCKETS; do
    install -m 644 "$DIR/$unit" "$UNITS/$unit"
done
for entrada in porta isolado; do
    install -m 644 "$DIR/$entrada.conf" "$UNITS/pdf-tools-leitor@$entrada.service.d/$entrada.conf"
done

systemctl daemon-reload
# as entradas param primeiro, para não religar o serviço no meio da atualização
systemctl stop $SOCKETS pdf-tools-leitor@porta.service pdf-tools-leitor@isolado.service 2>/dev/null || true
systemctl reset-failed 'pdf-tools-leitor@*' 2>/dev/null || true

desfazer() {
    echo "O leitor não respondeu; as entradas foram desligadas." >&2
    journalctl -u 'pdf-tools-leitor@*' -n 20 --no-pager >&2 || true
    systemctl disable --now $SOCKETS 2>/dev/null || true
    exit 1
}

systemctl enable --now $SOCKETS || desfazer

# 3. Conferência: duas vezes cada entrada, pois cada pedido é um processo novo
token=$(sed -n 's/^LEITOR_TOKEN=//p' "$ENV" | tr -d "\"'\r")
for i in 1 2; do
    r=$(printf 'header = "X-Token: %s"\n' "$token" | curl -sS -m 20 -K - http://127.0.0.1:8767/saude) || desfazer
    case "$r" in *'"ok": true'*) echo "porta: $r" ;; *) desfazer ;; esac
    r=$(curl -sS -m 20 --unix-socket /run/pdf-tools-leitor.sock http://leitor/saude) || desfazer
    case "$r" in *'"ok": true'*) echo "isolado: $r" ;; *) desfazer ;; esac
done

echo
echo "Pronto: 127.0.0.1:8767 e /run/pdf-tools-leitor.sock"
for entrada in porta isolado; do
    systemd-analyze security "pdf-tools-leitor@$entrada.service" | tail -1
done

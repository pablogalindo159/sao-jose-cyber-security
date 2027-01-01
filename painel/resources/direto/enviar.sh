#!/bin/sh
# Sao Jose Cyber Security: envia a leitura deste firewall ao painel. So envia, nao recebe ordens.
cd /usr/local/sjcyber || exit 1
umask 077
envia() {
    /usr/local/bin/curl -fsS -m 40 -o /dev/null -H @chave -H 'Content-Type: application/octet-stream' --data-binary @"$1" '@URL@/api/v1/direto'"$2"
}
case "$1" in
dados)
    # Uma leitura lenta nao pode acumular com a do minuto seguinte.
    [ -z "$SJ_TRAVA" ] && exec env SJ_TRAVA=1 /usr/bin/lockf -s -t 0 /tmp/sjcyber.trava /bin/sh "$0" dados
    SSH_ORIGINAL_COMMAND=dados /usr/local/bin/php leitura.php > dados.tmp 2>/dev/null
    envia dados.tmp ''
    r=$?
    rm -f dados.tmp
    exit $r ;;
copia) envia /conf/config.xml /copia/0/1 ;;
*) echo 'use: enviar.sh dados | copia'; exit 1 ;;
esac

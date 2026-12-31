#!/bin/sh
# Avisa no WhatsApp se o painel cair. Rode em OUTRA máquina, pelo cron:
# * * * * * /caminho/vigia-painel.sh
# Crie ao lado o arquivo vigia.conf (chmod 600) com:
#   PAINEL=https://cyber.seudominio.com.br
#   EVO_URL=https://endereco-da-evolution
#   EVO_INSTANCIA=nome
#   EVO_CHAVE=chave
#   NUMERO=5541999999999
set -eu
D=$(cd "$(dirname "$0")" && pwd); . "$D/vigia.conf"; E="$D/.vigia-falhas"
n=$(cat "$E" 2>/dev/null || echo 0); case "$n" in ''|*[!0-9]*) n=0 ;; esac
avisar() {
  # A chave vai por arquivo de configuração, para não aparecer na lista de processos.
  printf 'header = "apikey: %s"\n' "$EVO_CHAVE" | curl -fsS -m 20 -K - -H 'Content-Type: application/json' \
    -d "{\"number\":\"$NUMERO\",\"text\":\"$1\"}" "$EVO_URL/message/sendText/$EVO_INSTANCIA" >/dev/null
}
if curl -fsS -m 15 -o /dev/null "$PAINEL/up"; then
  [ "$n" -lt 3 ] || avisar "✅ O painel São José Cyber Security voltou." || exit 1
  echo 0 > "$E"
else
  n=$((n+1)); 
  if [ "$n" = 3 ]; then avisar "🔴 O painel São José Cyber Security está fora do ar há 3 minutos." || n=2; fi
  echo "$n" > "$E"
fi

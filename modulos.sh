#!/bin/sh
# Liga módulos opcionais. Uso: ./modulos.sh zabbix|grafana|acesso
set -eu
cd "$(dirname "$0")"
[ -f .env ] || { echo "Instale o painel primeiro: ./instalar-servidor.sh dominio"; exit 1; }
umask 077
segredo() { grep -q "^$1=" .env || echo "$1=$(openssl rand -hex 20)" >> .env; }
marcar() { grep -q "^$1=" .env || echo "$1=1" >> .env; }
valor() { sed -n "s/^$1=//p" .env; }
ligado() { [ -n "$(docker compose --profile "$1" ps -q "$2" 2>/dev/null)" ]; }
IP=$(hostname -I 2>/dev/null | cut -d' ' -f1)
historico() {
  # O histórico longo no Grafana precisa dos dois módulos.
  ligado zabbix zabbix-banco && ligado grafana grafana || return 0
  docker compose --profile zabbix exec -T zabbix-banco psql -q -v ON_ERROR_STOP=1 -v senha="$(valor SJ_LEITURA_SENHA)" -U zabbix zabbix < modulos/zabbix/leitura.sql
  marcar SJ_GRAFICOS_LONGO
  docker compose up -d web tarefas
}
case "${1:-}" in
grafana)
  segredo SJ_GRAFANA_SENHA; segredo SJ_LEITURA_SENHA; marcar SJ_GRAFICOS
  docker compose exec -T banco psql -q -v ON_ERROR_STOP=1 -v senha="$(valor SJ_LEITURA_SENHA)" -U sjcyber sjcyber < modulos/grafana/leitura.sql
  docker compose --profile grafana up -d grafana
  docker compose up -d web tarefas
  historico
  echo "Pronto. Abra o painel: o menu ganhou o item Gráficos." ;;
zabbix)
  segredo SJ_ZABBIX_SENHA
  docker compose --profile zabbix up -d zabbix-banco zabbix-server zabbix-web
  echo "Preparando o Zabbix. Na primeira vez leva alguns minutos."
  docker compose exec -T tarefas php artisan sj:zabbix-iniciar || echo "Já configurado antes? Então está tudo certo."
  historico
  echo "Tela do Zabbix, só se precisar: ssh -L 8081:127.0.0.1:8081 usuario@$IP  e http://localhost:8081" ;;
acesso)
  docker compose --profile acesso up -d
  echo "Abra as portas 21115 a 21117 TCP e 21116 UDP. Chave pública:"
  sleep 3; docker compose exec -T rustdesk-id cat /root/id_ed25519.pub || echo "(ainda não criada, rode de novo)"; echo ;;
*) echo "Uso: $0 zabbix|grafana|acesso"; exit 1 ;;
esac

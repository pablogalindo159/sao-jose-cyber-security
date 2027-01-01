#!/bin/sh
# Baixa a versão nova do GitHub e atualiza o painel. Uso: ./atualizar.sh
set -eu
cd "$(dirname "$0")"
para() { echo; echo "PAROU: $*"; exit 1; }
[ -f .env ] || para "instale primeiro: ./instalar-servidor.sh dominio"
! grep -q '^SJ_INSTALANDO=1' .env || para "a instalação não terminou. Rode ./instalar-servidor.sh de novo."
[ -d .git ] || para "esta pasta não veio do GitHub."
[ -z "$(git status --porcelain --untracked-files=no)" ] || { git status --short --untracked-files=no; para "há arquivos do sistema alterados à mão nesta VPS. Me mande a lista acima."; }
git fetch -q origin main || para "não consegui baixar do GitHub. Confira a chave em Settings > Deploy keys."
A=$(git rev-parse HEAD); N=$(git rev-parse origin/main)
[ "$A" != "$N" ] || { echo "Já está na versão mais nova."; exit 0; }
echo "Novidades:"; git log --format='- %s' "$A..$N" | head -20
echo "Fazendo a cópia de segurança..."
./backup.sh || para "o backup falhou, então nada foi atualizado."
git merge -q --ff-only origin/main || para "a versão desta VPS não combina com a do GitHub."
# Se a montagem falhar, o painel que está no ar continua: o Docker só troca no fim.
docker compose build || { git reset -q --hard "$A"; para "a montagem falhou. O painel continua na versão anterior."; }
M=$(git diff --name-only "$A" "$N")
docker compose up -d
case "$M" in *modulos/web/*) docker compose up -d --no-deps --force-recreate web ;; esac
for p in grafana zabbix acesso; do
  [ -z "$(docker compose --profile $p ps -q 2>/dev/null | head -1)" ] || case "$p" in
    grafana) [ -z "$(docker compose --profile grafana ps -q grafana)" ] || docker compose --profile grafana up -d ;;
    zabbix) [ -z "$(docker compose --profile zabbix ps -q zabbix-server)" ] || docker compose --profile zabbix up -d ;;
    acesso) [ -z "$(docker compose --profile acesso ps -q rustdesk-id)" ] || docker compose --profile acesso up -d ;;
  esac
done
echo "Conferindo..."
n=0; until docker compose exec -T web curl -fsS -m 5 -o /dev/null http://127.0.0.1:8000/up >/dev/null 2>&1; do n=$((n+1)); [ $n -lt 60 ] || { docker compose logs --tail 60 web; para "o painel não voltou. Me mande as linhas acima. A cópia de segurança está em backups/protegidos."; }; sleep 3; done
case "$M" in *modulos/nginx/*) echo "Aviso: o modelo do site no nginx mudou. Me avise para eu passar o comando." ;; esac
[ -f /etc/cron.d/sjcyber-backup ] || echo "Falta ligar o backup diário: ./backup.sh --ligar"
echo "Pronto: atualizado."

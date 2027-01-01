#!/bin/sh
# Volta o painel de um backup. Uso: ./restaurar.sh backups/protegidos/sjcyber-AAAAMMDD-HHMM.tar.gpg
# Em VPS nova: instale o painel primeiro e crie o arquivo .senha-backup com a senha guardada.
set -eu
A=$(realpath "${1:?informe o arquivo}"); cd "$(dirname "$0")"; umask 077
para() { echo "PAROU: $*" >&2; exit 1; }
[ -s .senha-backup ] || para "crie o arquivo .senha-backup com a senha guardada."
[ -f .env ] || para "instale o painel antes: ./instalar-servidor.sh dominio"
T=$(mktemp -d); G=$(mktemp -d); trap 'gpgconf --homedir "$G" --kill all 2>/dev/null || true; rm -rf "$T" "$G"' EXIT
gpg --homedir "$G" --batch --quiet --pinentry-mode loopback --passphrase-file .senha-backup --decrypt "$A" | tar -C "$T" -xf - || para "não abriu. Confira a senha."
[ -s "$T/sjcyber.dump" ] || para "o arquivo não tem o banco."
echo "Isto troca TODOS os dados atuais do painel pelos de $(basename "$A")."
if [ "${2:-}" != "--sim" ]; then printf 'Digite RESTAURAR para continuar: '; read -r R; [ "$R" = RESTAURAR ] || para "cancelado."; fi
# Sem a chave original, senhas de equipamentos e 2FA não abrem.
K=$(grep '^APP_KEY=' "$T/env"); { grep -v '^APP_KEY=' .env; echo "$K"; } > .env.novo; cat .env.novo > .env; rm -f .env.novo
docker compose stop web tarefas
docker compose exec -T banco psql -q -U sjcyber -d postgres -c 'DROP DATABASE sjcyber WITH (FORCE)' -c 'CREATE DATABASE sjcyber'
docker compose exec -T banco pg_restore -U sjcyber -d sjcyber --no-owner < "$T/sjcyber.dump"
docker compose up -d --force-recreate web tarefas
docker compose exec -T web tar -C /app/storage/app -xzf - < "$T/arquivos.tgz"
if [ -d "$T/acesso" ]; then mkdir -p backups/acesso-restaurado && cp -r "$T/acesso/." backups/acesso-restaurado/; echo "As chaves do acesso remoto estão em backups/acesso-restaurado."; fi
echo "Pronto. Entre no painel e confira."

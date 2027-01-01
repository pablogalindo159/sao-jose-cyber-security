#!/bin/sh
# Backup do painel: banco, arquivos, chaves e acesso remoto, em um arquivo só e cifrado.
#   ./backup.sh           faz um backup agora
#   ./backup.sh --ligar   faz um agora, agenda todo dia às 2h e mostra a senha para guardar
set -eu
cd "$(dirname "$0")"; umask 077; export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"
para() { echo "PAROU: $*" >&2; exit 1; }
command -v gpg >/dev/null || para "falta o gpg. Rode: apt-get install -y gnupg"
P=backups/protegidos; S=.senha-backup; mkdir -p "$P"
[ -s "$S" ] || { openssl rand -base64 30 > "$S.novo" && mv "$S.novo" "$S"; }
T=$(mktemp -d backups/.montando.XXXXXX); G=$(mktemp -d); trap 'gpgconf --homedir "$G" --kill all 2>/dev/null || true; rm -rf "$T" "$G" "$P/.parcial"' EXIT
D=$(date +%Y%m%d-%H%M); N="sjcyber-$D.tar.gpg"
docker compose exec -T banco pg_dump -U sjcyber -Fc sjcyber > "$T/sjcyber.dump"
docker compose exec -T web tar -C /app/storage/app -czf - . > "$T/arquivos.tgz"
cp .env "$T/env"
# A chave do servidor de acesso remoto está dentro dos apps instalados: perdê-la obriga a refazer todos.
if [ -n "$(docker compose --profile acesso ps -q rustdesk-id 2>/dev/null)" ]; then
  docker compose --profile acesso cp rustdesk-id:/root "$T/acesso" >/dev/null 2>&1 || echo "Aviso: a chave do acesso remoto não entrou nesta cópia." >&2
fi
tar -C "$T" -cf - . | gpg --homedir "$G" --batch --yes --quiet --pinentry-mode loopback --passphrase-file "$S" --symmetric --cipher-algo AES256 -o "$P/.parcial"
# Abre o que acabou de gravar: backup que não abre não é backup.
gpg --homedir "$G" --batch --quiet --pinentry-mode loopback --passphrase-file "$S" --decrypt "$P/.parcial" 2>/dev/null | tar -tf - | grep -q 'sjcyber\.dump$' || para "o backup gravado não abriu."
mv "$P/.parcial" "$P/$N"
printf '{"arquivo":"%s","sha256":"%s","em":%s}\n' "$N" "$(sha256sum "$P/$N" | cut -d' ' -f1)" "$(date +%s)" > "$P/.ultimo" && mv "$P/.ultimo" "$P/ultimo.json"
find backups -type f -mtime +14 \( -name 'sjcyber-*' -o -name 'arquivos-*' -o -name 'env-*' \) -delete
echo "Backup pronto: $P/$N ($(du -h "$P/$N" | cut -f1))"
if [ "${1:-}" = "--ligar" ]; then
  printf '# Backup do painel São José Cyber Security\n0 2 * * * root %s/backup.sh >/var/log/sjcyber-backup.log 2>&1\n' "$(pwd)" > /etc/cron.d/sjcyber-backup && chmod 644 /etc/cron.d/sjcyber-backup
  if crontab -l 2>/dev/null | grep -v '^ *#' | grep -q 'backup\.sh'; then echo "Aviso: já havia um agendamento com backup.sh em 'crontab -e'. Apague a linha antiga para não rodar duas vezes."; fi
  echo; echo "Agendado para todo dia às 2h."
  echo "GUARDE ESTA SENHA fora da VPS. Sem ela, nenhuma cópia abre:"; echo; cat "$S"; echo
fi

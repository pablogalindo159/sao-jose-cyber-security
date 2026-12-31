#!/bin/sh
# Backup do banco e da chave. Agende no cron e copie a pasta para outro lugar.
set -eu
cd "$(dirname "$0")"; umask 077; mkdir -p backups
D=$(date +%Y%m%d-%H%M)
docker compose exec -T banco pg_dump -U sjcyber -Fc sjcyber > "backups/.parcial"
mv backups/.parcial "backups/sjcyber-$D.dump"; docker compose exec -T web tar -C /app/storage/app -czf - . > "backups/arquivos-$D.tgz"; cp .env "backups/env-$D"
find backups -type f -mtime +14 -delete

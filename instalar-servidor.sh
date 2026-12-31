#!/bin/sh
# Primeira instalação do painel. Uso: ./instalar-servidor.sh cyber.seudominio.com.br
# Se já houver um nginx com outros sites nesta máquina, o painel fica atrás dele, com um site próprio.
set -eu
cd "$(dirname "$0")"
para() { echo; echo "PAROU: $*"; echo "Nada foi mudado nos outros sites."; exit 1; }
[ $# = 1 ] || { echo "Uso: $0 dominio-do-painel"; exit 1; }
case "$1" in *[!a-zA-Z0-9.-]*|*://*|-*|.*) echo "Informe só o domínio, sem https://"; exit 1 ;; esac
D=$(printf %s "$1" | tr 'A-Z' 'a-z')
valor() { sed -n "s/^$1=//p" .env; }
if [ -f .env ]; then
  grep -q '^SJ_INSTALANDO=1' .env || { echo "Já instalado. Para atualizar use: docker compose up -d --build"; exit 1; }
  [ "$(valor DOMINIO)" = "$D" ] || para "a instalação começou com o domínio $(valor DOMINIO). Use o mesmo."
  echo "Continuando a instalação que parou."
fi
docker compose version >/dev/null 2>&1 && docker buildx version >/dev/null 2>&1 || para "falta uma parte do Docker. Rode: apt update && apt install -y docker-compose-v2 docker-buildx"
docker info >/dev/null 2>&1 || para "o Docker não respondeu. Rode como root, ou confira com: systemctl status docker"

ocupada() { [ -n "$(ss -ltnH "sport = :$1" 2>/dev/null)" ]; }
SITE=/etc/nginx/sites-available/sjcyber.conf
LIGA=/etc/nginx/sites-enabled/sjcyber.conf
NGINX=
if [ -f .env ]; then NGINX=$(valor SJ_ATRAS_DO_NGINX)
elif ocupada 80 || ocupada 443; then
  ss -ltnpH '( sport = :80 or sport = :443 )' | grep -v '"nginx"' | grep -q . && para "as portas 80 e 443 estão em uso por algo que não é o nginx. Me mande a saída de: ss -ltnp"
  NGINX=1
fi
if [ -n "$NGINX" ]; then
  echo "Já existe um nginx aqui: o painel vai ficar atrás dele."
  [ "$(id -u)" = 0 ] || para "rode como root."
  [ -d /etc/nginx/sites-enabled ] || para "este nginx não usa a pasta sites-enabled."
  nginx -t 2>/dev/null || para "a configuração atual do nginx já tem um erro. Veja com: nginx -t"
  command -v certbot >/dev/null || para "falta o certbot. Rode: apt install -y certbot python3-certbot-nginx"
  certbot plugins 2>/dev/null | grep -q '^\* nginx' || para "falta o complemento do certbot. Rode: apt install -y python3-certbot-nginx"
  if ! grep -qsF "server_name $D;" "$SITE" && nginx -T 2>/dev/null | grep -vE '^[[:space:]]*#' | grep -E '(^|[[:space:];{])server_name[[:space:]]' | tr ' ;\t' '\n\n\n' | tr 'A-Z' 'a-z' | grep -xF "$D" >/dev/null; then para "o domínio $D já é usado por outro site neste nginx."; fi
  IPS=$(getent ahostsv4 "$D" | cut -d' ' -f1 | sort -u) || true
  [ -n "$IPS" ] || para "o domínio $D ainda não aponta para lugar nenhum. Crie um registro A com o IP desta VPS e espere alguns minutos."
  for i in $IPS; do hostname -I | tr ' ' '\n' | grep -qxF "$i" || para "o domínio $D aponta para $i, que não é o IP desta VPS ($(hostname -I | cut -d' ' -f1)). Se usa Cloudflare, deixe a nuvem cinza."; done
fi

if [ ! -f .env ]; then
  umask 077
  sed -e "s#^APP_URL=.*#APP_URL=https://$D#" \
      -e "s#^APP_KEY=.*#APP_KEY=base64:$(openssl rand -base64 32)#" \
      -e "s#^DB_PASSWORD=.*#DB_PASSWORD=$(openssl rand -hex 24)#" painel/.env.example > .env.novo
  { echo "DOMINIO=$D"; echo "SJ_INSTALANDO=1"; } >> .env.novo
  if [ -n "$NGINX" ]; then
    P=8090; while ocupada $P || ocupada $((P+1)); do P=$((P+2)); [ $P -lt 8190 ] || para "não achei porta interna livre."; done
    { echo "SJ_ATRAS_DO_NGINX=1"
      echo "SJ_SERVIDOR=:80"
      echo "SJ_PORTA_HTTP=127.0.0.1:$P"
      echo "SJ_PORTA_HTTPS=127.0.0.1:$((P+1))"
      echo "SJ_PROXIES=172.16.0.0/12,192.168.0.0/16"; } >> .env.novo
  fi
  mv .env.novo .env
fi

echo "Montando o painel. Na primeira vez leva alguns minutos."
docker compose up -d --build
echo "Aguardando o painel..."
n=0; until docker compose exec -T web curl -fsS -m 5 -o /dev/null http://127.0.0.1:8000/up >/dev/null 2>&1; do n=$((n+1)); [ $n -lt 60 ] || { docker compose logs --tail 60 web; para "o painel não ligou. Me mande as linhas acima."; }; sleep 3; done

if [ -n "$NGINX" ]; then
  P=$(valor SJ_PORTA_HTTP); P=${P##*:}
  if [ ! -f "/etc/letsencrypt/live/$D/fullchain.pem" ]; then
    echo "Pedindo o certificado de $D."
    certbot certonly --nginx -d "$D" --deploy-hook "systemctl reload nginx" || para "o certificado não saiu. Corrija o que o certbot mostrou e rode este script de novo."
  fi
  sed -e "s#@DOMINIO@#$D#g" -e "s#@PORTA@#$P#g" modulos/nginx/site.conf > "$SITE"
  chmod 644 "$SITE"; ln -sf "$SITE" "$LIGA"
  # Só recarrega se a configuração inteira estiver certa; senão, tira o que pôs.
  if ! nginx -t; then rm -f "$LIGA"; para "o nginx recusou o site novo, que já foi retirado. Me mande as linhas acima."; fi
  systemctl reload nginx
fi
echo "Crie o primeiro administrador:"
docker compose exec web php artisan sj:admin
sed -i '/^SJ_INSTALANDO=1$/d' .env
echo "Pronto: https://$D"

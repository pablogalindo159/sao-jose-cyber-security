#!/bin/sh
# Wazuh em um servidor SEPARADO do painel (8 GB de RAM livres).
# Uso: sudo ./instalar-wazuh.sh IP-DA-VPN
# As telas e APIs só respondem nesse IP. Não use o IP público.
set -eu
V=v4.14.12
[ $# = 1 ] || { echo "Uso: $0 IP-interno-ou-da-VPN"; exit 1; }
[ "$(id -u)" = 0 ] || { echo "Rode com sudo."; exit 1; }
case "$1" in 10.*|192.168.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*|127.0.0.1) ;; *) echo "Use um IP interno ou da VPN."; exit 1 ;; esac
case "$1" in *[!0-9.]*) echo "IP inválido."; exit 1 ;; esac
[ ! -e /opt/wazuh-docker ] || { echo "/opt/wazuh-docker já existe."; exit 1; }
echo 'vm.max_map_count=262144' > /etc/sysctl.d/99-wazuh.conf; sysctl -q -w vm.max_map_count=262144
git clone -q --depth 1 -b "$V" https://github.com/wazuh/wazuh-docker.git /opt/wazuh-docker
cd /opt/wazuh-docker/single-node
sed -i -E "s/^( +- )\"([0-9]+:[0-9]+(\/udp)?)\"\$/\1\"$1:\2\"/; s/^( +- )443:5601\$/\1\"$1:443:5601\"/" docker-compose.yml
[ "$(grep -c "\"$1:" docker-compose.yml)" = 6 ] || { echo "O arquivo do Wazuh mudou: confira as portas em $PWD/docker-compose.yml antes de subir."; exit 1; }
docker compose -f generate-indexer-certs.yml run --rm generator
docker compose up -d
echo "Tela: https://$1 (demora alguns minutos). Usuário admin, senha SecretPassword."
echo "ANTES DE USAR, troque as senhas padrão: documentation.wazuh.com, seção Docker, 'Change the password of Wazuh users'."
echo "No painel: Configurações, Zabbix e Wazuh, endereço https://$1:9200"

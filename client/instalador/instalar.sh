#!/bin/sh
# Instala o São José Cyber Security no Linux.
# Uso: curl -fsSL PAINEL/instalar.sh | sudo sh -s -- CODIGO
set -eu
SERVIDOR="__SERVIDOR__"
main() {
  [ "$(id -u)" = 0 ] || { echo "Execute com sudo."; exit 1; }
  [ -d /run/systemd/system ] || { echo "É necessário um Linux com systemd."; exit 1; }
  case "$(uname -m)" in
    x86_64) A=amd64 ;; aarch64|arm64) A=arm64 ;;
    *) echo "Processador não suportado: $(uname -m)"; exit 1 ;;
  esac
  if [ $# -lt 1 ] && [ ! -f /etc/sj-cyber/config.json ]; then echo "Informe o código de ativação."; exit 1; fi
  mkdir -p /opt/sj-cyber
  T=$(mktemp /opt/sj-cyber/.novo.XXXXXX)
  trap 'rm -f "$T"' EXIT
  curl -fsSL "$SERVIDOR/baixar/sjcyber-linux-$A" -o "$T"
  chmod 755 "$T"
  if [ $# -ge 1 ]; then "$T" ativar --servidor "$SERVIDOR" --codigo "$1"; fi
  mv -f "$T" /opt/sj-cyber/sjcyber
  /opt/sj-cyber/sjcyber instalar-servico
  echo "Instalado. Para remover: sudo /opt/sj-cyber/sjcyber remover"
}
main "$@"

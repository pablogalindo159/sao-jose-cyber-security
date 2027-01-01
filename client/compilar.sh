#!/bin/sh
# Gera e assina os instaladores em ../painel/instaladores.
# Uso: ./compilar.sh https://endereco-do-painel
# Precisa de: Go 1.24+ e nsis. Para embutir o acesso remoto, ponha extras/InfoSaoJoseRemoto.exe (ou rustdesk.exe).
set -eu
cd "$(dirname "$0")"
SERV="${1:-}"
V=1.15.0
D=../painel/instaladores
mkdir -p saida "$D"
PUB=$(go run ./ferramentas/assinar)
f="-s -w -X main.versao=$V -X main.servidor=$SERV -X main.chavePublica=$PUB"
export CGO_ENABLED=0
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "$f" -o saida/sjcyber.exe .
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "$f -H windowsgui -X main.modo=bandeja" -o saida/sjcyber-bandeja.exe .
for a in amd64 arm64; do GOOS=linux GOARCH=$a go build -trimpath -ldflags "$f" -o "$D/sjcyber-linux-$a" .; done
# Com certificado digital, assine aqui saida/sjcyber.exe e, no fim, o SJCyberSetup.exe.
cp saida/sjcyber.exe "$D/sjcyber.exe"
( cd instalador && makensis -V2 -DSERVIDOR="$SERV" -DSAIDA="../$D/SJCyberSetup.exe" setup.nsi )
cp instalador/instalar.sh "$D/instalar.sh"
go run ./ferramentas/assinar "$V" "$D" windows-amd64=sjcyber.exe linux-amd64=sjcyber-linux-amd64 linux-arm64=sjcyber-linux-arm64
ls -lh "$D"

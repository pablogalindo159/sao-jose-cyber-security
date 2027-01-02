# O arquivo de restauracao traz tudo, ate usuarios e senhas: sai do roteador assim que e enviado.
:do {
  /system backup save name=sj-copia dont-encrypt=yes
  :delay 3s
  $envia arq="sj-copia.backup" rota="copia-sistema" bin=true
} on-error={ :set ok false }
:do { /file remove sj-copia.backup } on-error={}

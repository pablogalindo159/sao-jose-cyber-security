# Sao Jose Cyber Security: copia da configuracao.
:local envia do={
  :local t [/file get [/file find where name=$arq] size]
  :local p 0
  :local i 0
  :while ($p < $t) do={
    :local b ([/file read file=$arq offset=$p chunk-size=24000 as-value]->"data")
    :if ($bin = 1) do={ :set b [:convert $b to=base64] }
    :set p ($p + 24000)
    :local f 0
    :if ($p >= $t) do={ :set f 1 }
    /tool fetch url="@URL@/api/v1/direto/$rota/$i/$f" http-method=post http-header-field="Authorization: Bearer @TOKEN@,Content-Type: text/plain" http-data=$b output=none@CERT@
    :set i ($i + 1)
    :delay 1s
  }
}
:local ok true
:do {
  /export@SEGREDOS@ file=sj-copia
  :delay 3s
  $envia arq="sj-copia.rsc" rota="copia" bin=0
} on-error={ :set ok false }
:do { /file remove sj-copia.rsc } on-error={}
#SISTEMA#
:if (!$ok) do={ :error "SJ-DIRETO-COPIA: a copia da configuracao falhou" }

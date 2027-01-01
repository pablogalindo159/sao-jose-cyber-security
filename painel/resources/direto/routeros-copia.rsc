# Sao Jose Cyber Security: copia da configuracao, sem as senhas.
/export file=sj-copia
:delay 3s
:local t [/file get sj-copia.rsc size]
:local p 0
:local i 0
:while ($p < $t) do={
  :local b ([/file read file=sj-copia.rsc offset=$p chunk-size=30000 as-value]->"data")
  :set p ($p + 30000)
  :local f 0
  :if ($p >= $t) do={ :set f 1 }
  /tool fetch url="@URL@/api/v1/direto/copia/$i/$f" http-method=post http-header-field="Authorization: Bearer @TOKEN@,Content-Type: text/plain" http-data=$b output=none@CERT@
  :set i ($i + 1)
  :delay 1s
}
/file remove sj-copia.rsc

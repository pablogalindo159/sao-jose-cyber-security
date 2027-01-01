#!/bin/bash
# confere.sh TIPO: mostra o que chegou e falha se faltar o principal.
cd painel
php artisan tinker --execute='
$d=App\Models\Dispositivo::where("tipo","'"$1"'")->first();$x=$d->dados??[];
echo json_encode(["direto_em"=>(string)$d->direto_em,"situacao"=>$d->situacao()]+array_diff_key($x,["logs"=>1,"servicos"=>1]),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),"\n";
echo "SERVICOS ",count($x["servicos"]??[])," LOGS ",json_encode(array_slice($x["logs"]??[],-5),JSON_UNESCAPED_SLASHES),"\n";
$k=App\Models\Copia::where("dispositivo_id",$d->id)->first();echo "COPIA ",$k?->tamanho??0," ",json_encode(substr((string)$k?->conteudo,0,160)),"\n";
$e=App\Models\Evento::where("dispositivo_id",$d->id)->get(["tipo","usuario","ip"]);echo "EVENTOS $e\n";
$f=array_filter(["versao"=>empty($x["versao"]),"cpu"=>!isset($x["cpu"]),"memoria"=>empty($x["memoria"]),"ligado_ha"=>empty($x["ligado_ha"]),"interfaces"=>count($x["interfaces"]??[])<2,"trafego"=>!collect($x["interfaces"]??[])->max("rx"),"velocidade"=>!collect($x["interfaces"]??[])->max("rx_bps"),"links"=>!collect($x["links"]??[])->contains(fn($l)=>$l["uso"]&&$l["ok"]&&$l["principal"]),"envio"=>!$d->direto_em?->gt(now()->subSeconds(100)),"copia"=>"'"$2"'"!=="semcopia"&&!$k]);
echo $f?"FALTOU ".implode(",",array_keys($f)):"TUDO_CERTO","\n";' | tee /tmp/r.txt
grep -q TUDO_CERTO /tmp/r.txt

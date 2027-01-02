#!/bin/bash
# Painel de teste para os roteadores virtuais: eles o enxergam em 10.0.2.2.
set -e
cd painel
composer install --no-interaction --prefer-dist -q
cp .env.example .env
touch /tmp/teste.sqlite
sed -i -e 's#^APP_URL=.*#APP_URL=http://10.0.2.2:8000#' -e 's#^DB_CONNECTION=.*#DB_CONNECTION=sqlite#' -e 's#^DB_HOST=.*##' -e 's#^DB_DATABASE=.*#DB_DATABASE=/tmp/teste.sqlite#' .env
printf '\nSJ_CREDENCIAIS_SEM_HTTPS=true\nCACHE_STORE=file\nQUEUE_CONNECTION=sync\nSESSION_DRIVER=file\n' >> .env
php artisan key:generate --force -q
php artisan migrate --force -q
php artisan tinker --execute='
$c=App\Models\Cliente::create(["nome"=>"Teste","ativo"=>true,"autorizado_em"=>now()]);
foreach(["mikrotik","pfsense","opnsense"] as $t){$d=App\Models\Dispositivo::create(["cliente_id"=>$c->id,"nome"=>$t,"tipo"=>$t,"ip"=>"10.0.2.15","fazer_backup"=>true,"copia_completa"=>$t==="mikrotik"]);
$k=App\Services\LeituraDireta::novaChave($d);file_put_contents("/tmp/cmd-$t",App\Services\LeituraDireta::comando($d,$k));}
config(["app.url"=>"https://cyber.infosaojose.com.br"]);$d=App\Models\Dispositivo::first();file_put_contents("/tmp/cmd-https",App\Services\LeituraDireta::comando($d,str_repeat("a",48)));'
# Script de antes, para comparar o peso.
git fetch -q --depth 1 origin bdf5700 2>/dev/null || git fetch -q --deepen 30 || true
git show bdf5700:painel/resources/direto/routeros.rsc 2>/dev/null | sed -e '/#7#/d' -e 's#@URL@#http://10.0.2.2:8000#;s#@TOKEN@#x#;s#@CERT@##' -e '/^\/tool fetch/d' > /tmp/antigo.txt || true
php artisan tinker --execute='$m=new ReflectionMethod(App\Services\LeituraDireta::class,"ros");file_put_contents("public/antigo.rsc","/system script add name=ANTIGO policy=read,write,test,policy source=".$m->invoke(null,file_get_contents("/tmp/antigo.txt"))."\n");'
php artisan tinker --execute='$m=new ReflectionMethod(App\Services\LeituraDireta::class,"ros");$t=strtr(file_get_contents(resource_path("direto/routeros.rsc")),["#7#\n"=>"","@MIN@"=>"10"]);$t=preg_replace("#^/tool fetch.*$#m","",$t);file_put_contents("public/novo.rsc","/system script add name=NOVO policy=read,write,test,policy source=".$m->invoke(null,$t)."\n");'
PHP_CLI_SERVER_WORKERS=4 nohup php artisan serve --host=0.0.0.0 --port=8000 > /tmp/painel.txt 2>&1 &
for i in $(seq 20); do curl -fsS -o /dev/null http://127.0.0.1:8000/up && exit 0; sleep 1; done
exit 1

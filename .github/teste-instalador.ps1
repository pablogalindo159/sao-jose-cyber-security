$ErrorActionPreference = 'Continue'
$falhas = 0
function Diz($t) { Write-Host "::notice::$t" }
function Confere($nome, $ok, $extra = '') { if ($ok) { Write-Host "OK $nome $extra"; $script:linhas += "OK $nome $extra" } else { $script:falhas++; $script:linhas += "FALHOU $nome $extra" } }
$linhas = @()
Set-Location painel
@'
<?php
require __DIR__.'/vendor/autoload.php'; $app = require __DIR__.'/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{Cliente, CodigoAtivacao, Maquina, Comando};
$m = Maquina::first();
switch ($argv[1]) {
case 'criar': $c = Cliente::create(['nome' => 'Teste', 'autorizado_em' => now(), 'ativo' => true]); $x = CodigoAtivacao::gerarTexto(); CodigoAtivacao::create(['cliente_id' => $c->id, 'hash' => CodigoAtivacao::hashDe($x), 'final' => 'AAAA', 'limite_usos' => 1, 'expira_em' => now()->addDay()]); echo $x; break;
case 'id': echo $m?->rustdesk_id; break;
case 'visto': echo $m?->visto_em ? 'sim' : 'nao'; break;
case 'pedir': Comando::create(['maquina_id' => $m->id, 'tipo' => $argv[2], 'parametros' => ['senha' => Illuminate\Support\Str::random(24)]]); break;
case 'estado': $c = Comando::latest('id')->first(); echo $c->estado.'|'.$c->resultado.'|'.($m->senha_fixa ? 'guardada' : 'sem senha'); break;
}
'@ | Set-Content -Encoding utf8NoBOM t.php
$srv = Start-Process php -ArgumentList '-S','127.0.0.1:8000','-t','public','vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php' -PassThru -WindowStyle Hidden -RedirectStandardError serv.log
Start-Sleep 5
$cod = php t.php criar
Confere 'painel local' ($cod -like 'SJ-*')

$setup = (Resolve-Path instaladores/SJCyberSetup.exe).Path
$mp = Get-ChildItem 'C:\ProgramData\Microsoft\Windows Defender\Platform\*\MpCmdRun.exe','C:\Program Files\Windows Defender\MpCmdRun.exe' -ErrorAction SilentlyContinue | Select-Object -First 1
if ($mp) { & $mp.FullName -SignatureUpdate | Select-Object -Last 1; $s = & $mp.FullName -Scan -ScanType 3 -File $setup -DisableRemediation; $linhas += "INFO Defender instalador: codigo $LASTEXITCODE $($s | Select-Object -Last 2)" }

$t0 = Get-Date
$p = Start-Process $setup -ArgumentList '/S','/SERVIDOR=http://127.0.0.1:8000',"/CODIGO=$cod" -PassThru
$fim = $p.WaitForExit(300000)
Confere 'instalador terminou' ($fim -and $p.ExitCode -eq 0) "codigo $($p.ExitCode) em $([int]((Get-Date)-$t0).TotalSeconds)s"
$rd = 'C:\Program Files\InfoSaoJoseRemoto\InfoSaoJoseRemoto.exe'
Confere 'acesso remoto instalado' (Test-Path $rd)
$sv = Get-Service | Where-Object { $_.Name -match 'SJCyber|InfoSaoJose|RustDesk' }
Confere 'servicos rodando' (($sv | Where-Object Status -eq 'Running').Count -ge 2) (($sv | ForEach-Object { "$($_.Name)=$($_.Status)" }) -join ', ')
if ($mp -and (Test-Path $rd)) { & $mp.FullName -Scan -ScanType 3 -File (Split-Path $rd) -DisableRemediation | Out-Null; $linhas += "INFO Defender acesso remoto: codigo $LASTEXITCODE" }

foreach ($porta in 21115,21116,21117) { $r = Test-NetConnection cyber.infosaojose.com.br -Port $porta -WarningAction SilentlyContinue; Confere "porta $porta de fora" $r.TcpTestSucceeded }

$id = ''
for ($i = 0; $i -lt 60 -and -not $id; $i++) { Start-Sleep 10; $id = php t.php id }
Confere 'maquina apareceu no painel' ((php t.php visto) -eq 'sim')
Confere 'painel recebeu o ID' ([bool]$id) "em $([int]((Get-Date)-$t0).TotalSeconds)s"

function Pede($tipo, $espera) {
  php t.php pedir $tipo
  for ($i = 0; $i -lt 18; $i++) { Start-Sleep 10; $e = php t.php estado; if ($e -match '^(ok|erro)\|') { break } }
  Confere $tipo ($e -like "ok|*|$espera") $e
}
if ($id) { Pede 'rustdesk_fixa' 'guardada'; Pede 'rustdesk_fixa' 'guardada'; Pede 'rustdesk_fixa_fim' 'sem senha' }

$pids = (Get-Process InfoSaoJoseRemoto -ErrorAction SilentlyContinue).Id
$con = Get-NetTCPConnection -ErrorAction SilentlyContinue | Where-Object { $_.OwningProcess -in $pids -and $_.RemotePort -ge 21115 -and $_.RemotePort -le 21119 }
$linhas += "INFO conexoes TCP com o servidor: $($con.Count)"
$log = Get-ChildItem C:\Windows\ServiceProfiles\LocalService\AppData\Roaming\InfoSaoJoseRemoto\log,"$env:APPDATA\InfoSaoJoseRemoto\log" -Recurse -Filter *.log -ErrorAction SilentlyContinue
$ln = $log | Get-Content -ErrorAction SilentlyContinue | Where-Object { $_ -match 'rendezvous|Latency|register|refused|mismatch|start_udp|start_tcp' -and $_ -notmatch 'password' } | Select-Object -First 8
$linhas += "INFO log: " + (($ln | ForEach-Object { $_.Substring(0, [Math]::Min(170, $_.Length)) }) -join ' // ')

$un = 'C:\Program Files\Sao Jose Cyber Security\remover.exe'
if (Test-Path $un) { $u = Start-Process $un -ArgumentList '/S' -PassThru; $null = $u.WaitForExit(120000); Start-Sleep 20; Confere 'desinstalar remove o monitoramento' (-not (Get-Service SJCyberSecurity -ErrorAction SilentlyContinue)); $linhas += "INFO apos desinstalar, acesso remoto ainda instalado: $(Test-Path $rd)" }
Diz (($linhas -join '%0A'))
Stop-Process $srv -Force
if ($falhas) { exit 1 }

<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Copia;
use App\Models\Dispositivo;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\LeituraDireta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DiretoTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        config(['sj.credenciais_sem_https' => true]);
    }

    private function como(string $papel): void
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function roteador(string $tipo, array $x = []): array
    {
        $d = Dispositivo::create($x + ['cliente_id' => $this->c->id, 'nome' => 'Borda', 'tipo' => $tipo, 'ip' => '192.168.0.1']);

        return [$d, LeituraDireta::novaChave($d)];
    }

    private function envia(string $token, string $corpo, string $rota = '', int $espera = 200)
    {
        RateLimiter::clear('ag:'.hash('sha256', $token).'127.0.0.1');

        return $this->call('POST', 'http://localhost/api/v1/direto'.$rota, [], [], [], ['HTTP_AUTHORIZATION' => "Bearer $token", 'CONTENT_TYPE' => 'text/plain'], $corpo)->assertStatus($espera);
    }

    private function ros(int $rx = 1000, array $mais = []): string
    {
        return implode("\n", ['SJ1',
            "sys\t7.18.2 (stable)\thAP ax3\t12\t1000\t250\t100\t40\t1w2d03:04:05",
            "if\tether1\tether\ttrue\tfalse\t$rx\t2000\tVivo", "if\tether2\tether\ttrue\tfalse\t5\t5\t", "if\tbridge\tbridge\ttrue\tfalse\t9\t9\t",
            "if\t<ovpn-maria>\tovpn-in\ttrue\tfalse\t70\t80\t",
            "rota\t10.0.2.2\t10.0.2.2%ether1\t1\ttrue\tfalse\tfalse\tmain\t\t\t", "rota\t10.0.2.2\t10.0.2.2%ether1\t1\ttrue\tfalse\tfalse\toutra\t\t\t",
            "dhcpc\tether1\tfalse\tyes\t1", "dhcpc\tether2\tfalse\tyes\t2",
            "ppp\tovpn\tmaria\t200.1.2.3\t10.8.0.2\t00:10:00", 'ppp_ok',
            "peer\t\tLoja 2\t10.9.0.2/32\tCHAVE=\twg1\t200.5.5.5\t10\t20\t1m30s",
            ...$mais,
            "lease\t192.168.0.9\tAA:BB:CC:DD:EE:FF\tpc-ana\tbound", 'fim', '']);
    }

    public function test_mikrotik_sem_computador_na_rede(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        $this->como('tecnico');
        $this->post('/dispositivos', ['cliente_id' => $this->c->id, 'nome' => 'Cam', 'tipo' => 'camera', 'ip' => '192.168.0.5'])->assertSessionHasErrors('maquina_id');
        $this->flushSession();
        $this->como('admin');
        $this->get('/dispositivos/novo?cliente='.$this->c->id.'&tipo=mikrotik')->assertOk()->assertSee('o roteador envia direto');
        $this->post('/dispositivos', ['cliente_id' => $this->c->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '192.168.0.1', 'permite_acoes' => 1, 'fazer_backup' => 1])->assertSessionHasNoErrors();
        $d = Dispositivo::sole();
        $this->assertSame(['routeros', false, true], [$d->integracao, $d->permite_acoes, $d->fazer_backup]);
        $this->post("/dispositivos/{$d->id}/direto")->assertRedirect("/dispositivos/{$d->id}/direto");
        $cmd = session('comando');
        $this->get("/dispositivos/{$d->id}/direto")->assertOk()->assertSee('Winbox');
        $this->assertMatchesRegularExpression('/Bearer ([A-Za-z0-9]{48})"/', $cmd);
        preg_match('/Bearer (\w{48})/', $cmd, $m);
        $t = $m[1];
        $this->como('tecnico');
        $this->get("/dispositivos/{$d->id}/direto")->assertForbidden();

        $this->envia($t, $this->ros(), '', 200);
        $d->refresh();
        $this->assertSame('online', $d->situacao());
        $x = $d->dados;
        $this->assertSame(['RouterOS 7.18.2 (stable)', 75, 60, 788645], [$x['versao'], (int) $x['memoria'], (int) $x['disco'], $x['ligado_ha']]);
        $this->assertSame([['Vivo (ether1)', true, true, true], ['ether2', false, false, false]], array_map(fn ($l) => [$l['nome'], $l['ok'], $l['uso'], $l['principal']], $x['links']));
        $this->assertSame(['maria', 90], [$x['ovpn_usuarios'][0]['nome'], $x['peers'][0]['handshake_ha']]);
        $this->assertSame(1, DB::table('vpn_sessoes')->whereNull('fim')->count());
        // A velocidade sai da diferença entre dois envios.
        $this->travel(60)->seconds();
        $this->envia($t, $this->ros(751000));
        $this->assertEqualsWithDelta(100000, $d->fresh()->dados['interfaces'][0]['rx_bps'], 200);
        $this->get($d->link())->assertOk()->assertSee('O próprio roteador')->assertDontSee('Copiar agora')->assertDontSee('mikrotik_usar_link');

        // Calou: três minutos depois está fora do ar.
        foreach (range(1, 4) as $i) {
            $this->travel(1)->minutes();
            $this->artisan('sj:verificar');
        }
        $this->assertSame(0, Incidente::where('tipo', 'offline')->count());
        $this->travel(1)->minutes();
        $this->artisan('sj:verificar');
        $i = Incidente::where('tipo', 'offline')->sole();
        $this->assertSame('critica', $i->severidade);
        $this->assertSame('offline', $d->fresh()->situacao());
        $this->envia($t, $this->ros(1));
        $this->assertNotNull($i->fresh()->resolvido_em);
        $this->assertSame('online', $d->fresh()->situacao());
    }

    public function test_senha_errada_no_mikrotik_vira_evento_uma_vez(): void
    {
        [$d, $t] = $this->roteador('mikrotik');
        $f = fn ($id) => "log\t*$id\t10:00:00\t,system,error\tlogin failure for user admin from 45.1.2.3 via winbox";
        $this->envia($t, $this->ros(1, [$f('1F')]));
        $this->assertSame(0, Evento::count());
        $this->envia($t, $this->ros(1, [$f('1F'), $f('20'), "log\t*21\t10:00:01\t,fetch,info\tDownload from painel FINISHED"]));
        $this->envia($t, $this->ros(1, [$f('1F'), $f('20')]));
        $this->assertSame('45.1.2.3', Evento::where('tipo', 'login_falha')->sole()->ip);
        $this->assertCount(2, $d->fresh()->dados['logs']);
        // Depois de reiniciar, a numeração recomeça.
        $this->envia($t, $this->ros(1, [$f('2')]));
        $this->envia($t, $this->ros(1, [$f('2'), $f('3')]));
        $this->assertSame(2, Evento::where('tipo', 'login_falha')->count());
    }

    public function test_firewall_e_chave(): void
    {
        [$d, $t] = $this->roteador('pfsense');
        [$e, $t2] = $this->roteador('opnsense');
        $j = fn ($x = []) => "lixo\nSJ1".json_encode($x + ['versao' => 'OPNsense 26.1', 'cpu' => 7.5, 'agora' => 1000000, 'interfaces' => [['nome' => 'WAN', 'tipo' => 'em0', 'ativa' => true, 'rx' => 10, 'tx' => 20]],
            'gateways' => [['nome' => 'WAN_GW', 'ip' => '200.1.1.1', 'estado' => 'down', 'ms' => 1, 'perda' => 100]], 'links' => [['id' => 'WAN_GW', 'nome' => 'WAN (WAN_GW)', 'ok' => false, 'uso' => true, 'principal' => true]],
            'ovpn' => [['nome' => 'Usuários', 'papel' => 'servidor', 'ativo' => true]], 'ovpn_usuarios' => [['servidor' => 'Usuários', 'nome' => 'joao', 'ip' => 'udp4:200.1.2.3:51234', 'desde' => 999000]],
            'peers' => [['nome' => 'Loja', 'handshake' => 999990, 'chave' => 'x']], 'certificados' => [['nome' => 'VPN', 'vence' => 1000000 + 5 * 86400]], 'logs' => ['a', 'b']]);
        $this->envia($t, $j());
        $x = $d->fresh()->dados;
        $this->assertSame('pfSense 26.1', $x['versao']);
        $this->assertSame([false, '200.1.2.3', 10, 5], [$x['gateways'][0]['ok'], $x['ovpn_usuarios'][0]['ip'], $x['peers'][0]['handshake_ha'], $x['certificados'][0]['dias']]);
        $this->assertGreaterThan(0, Incidente::where('dispositivo_id', $d->id)->count());
        $this->envia($t, $j(['logs' => ['b', "php-fpm: webConfigurator authentication error for user 'admin' from: 45.9.9.9"]]));
        $this->assertSame('45.9.9.9', Evento::where('tipo', 'login_falha')->sole()->ip);
        $this->envia($t2, $j());
        $this->assertSame('OPNsense 26.1', $e->fresh()->dados['versao']);

        foreach (['', 'SJ1', 'SJ1{"a":', 'qualquer'] as $r) {
            $this->envia($t, $r, '', 422);
        }
        // Tipos trocados não derrubam o painel.
        $this->envia($t, 'SJ1'.json_encode(['interfaces' => 'x', 'gateways' => [1, ['nome' => ['a']]], 'links' => [null], 'ovpn' => 3, 'logs' => [[1]], 'versao' => []]));
        $this->envia(str_repeat('a', 48), $j(), '', 401);
        $this->envia('', $j(), '', 401);
        $velha = $t;
        $t = LeituraDireta::novaChave($d);
        $this->envia($velha, $j(), '', 401);
        $this->c->update(['ativo' => false]);
        $this->envia($t, $j(), '', 401);
    }

    public function test_copia_em_partes(): void
    {
        [$d, $t] = $this->roteador('mikrotik');
        $this->envia($t, 'x', '/copia/0/1', 403);
        $d->update(['fazer_backup' => true]);
        $a = "# 2027-01-01 03:10:00 by RouterOS 7.18.2\n# model = x\n".str_repeat("/ip address add address=1.1.1.1\n", 20);
        $this->envia($t, $a, '/copia/0/0');
        $this->envia($t, '/fim', '/copia/2/1', 422);
        $this->envia($t, $a, '/copia/0/0');
        $this->envia($t, "/interface print\n", '/copia/1/1');
        $this->assertStringNotContainsString('by RouterOS', Copia::sole()->conteudo);
        // Só a data mudou: não é versão nova.
        $this->envia($t, str_replace('01-01', '01-02', $a), '/copia/0/0');
        $this->envia($t, "/interface print\n", '/copia/1/1');
        $this->assertSame(1, Copia::count());
        [$p, $tp] = $this->roteador('pfsense', ['fazer_backup' => true]);
        $this->envia($tp, str_repeat('<x/>', 50), '/copia/0/1', 422);
        $this->envia($tp, '<pfsense>'.str_repeat('<x/>', 50).'</pfsense>', '/copia/0/1');
        $this->assertSame(1, Copia::where('dispositivo_id', $p->id)->count());
    }

    public function test_a_chave_nao_fica_guardada_no_painel(): void
    {
        [$d, $t] = $this->roteador('mikrotik', ['fazer_backup' => true]);
        $this->envia($t, $this->ros(1, ["log\t*1\t10:00\t,system,info\tnew script added Bearer $t fim"]));
        $this->assertStringContainsString('Bearer [chave] fim', $d->fresh()->dados['logs'][0]);
        $q = substr($t, 0, 20)."\\\r\n    ".substr($t, 20);
        $this->envia($t, "# 1 by RouterOS 7.18\n/system script add source=\"Bearer $q fim\"\n".str_repeat('x', 60), '/copia/0/1');
        $this->assertStringContainsString('Bearer [chave] fim', Copia::sole()->conteudo);
    }

    public function test_copia_completa_e_arquivo_de_restauracao(): void
    {
        [$d, $t] = $this->roteador('mikrotik', ['fazer_backup' => true]);
        $ini = "# x by RouterOS 7.18\n/ip address add address=1.1.1.1\n".str_repeat("/a\n", 20);
        $this->envia($t, $ini, '/copia/0/1');
        $b = fn (string $m) => "\x88\xAC\xA1\xB1".pack('V', 8 + 300).str_pad($m, 300, "\0\xFF");
        $this->envia($t, base64_encode($b('a')), '/copia-sistema/0/1', 403);

        // Só administrador liga, e o painel pede para colar de novo.
        $f = ['nome' => 'Borda', 'tipo' => 'mikrotik', 'ip' => '192.168.0.1', 'fazer_backup' => 1, 'copia_completa' => 1, 'direto_min' => 5];
        $this->como('tecnico');
        $this->put("/dispositivos/{$d->id}", $f);
        $this->assertSame([false, 5], [$d->fresh()->copia_completa, $d->fresh()->direto_min]);
        $this->como('admin');
        $this->put("/dispositivos/{$d->id}", $f)->assertRedirect("/dispositivos/{$d->id}/direto")->assertSessionHas('aviso');
        $this->get("/dispositivos/{$d->id}/direto")->assertSee('gere o comando de novo')->assertSee('a cada 5 minutos');
        $s = $this->withToken($t)->get('http://localhost/api/v1/direto/instalar')->getContent();
        foreach (['show-sensitive', 'interval=5m', 'dont-encrypt=yes', 'ftp,sensitive', '4 5]] < 5)'] as $x) {
            $this->assertStringContainsString($x, $s);
        }
        $this->assertDoesNotMatchRegularExpression('/@[A-Z]+@|#SISTEMA#/', $s);

        $seg = "/interface wireguard add name=wg1 private-key=\\\r\n    \"SEGREDO1=\"\n/interface wireguard peers add public-key=\"PUBLICA=\" preshared-key=\"SEGREDO2\"\n/ppp secret add name=ana password=SEGREDO3\n";
        $this->envia($t, $ini.$seg, '/copia/0/1');
        // Passar a vir completa não é alguém mexendo no roteador.
        $this->assertSame(0, Evento::where('tipo', 'config_alterada')->count());
        $a = $b('tudo');
        $this->envia($t, base64_encode(substr($a, 0, 150)), '/copia-sistema/0/0');
        $this->envia($t, base64_encode(substr($a, 150)), '/copia-sistema/1/1');
        $this->envia($t, base64_encode(substr($a, 0, 200)), '/copia-sistema/0/1', 422);
        $this->envia($t, 'não é base64', '/copia-sistema/0/1', 422);
        $c = Copia::latest('id')->first();
        $this->assertTrue($c->completa);
        $this->assertStringNotContainsString(base64_encode($a), DB::table('copias')->where('id', $c->id)->value('sistema'));

        $this->assertSame($a, $this->get("/copias/{$c->id}/sistema")->assertOk()->getContent());
        $this->assertStringContainsString('SEGREDO1', $this->get("/copias/{$c->id}/baixar")->getContent());
        $this->get("/copias/{$c->id}")->assertOk()->assertSee('PUBLICA=')->assertDontSee('SEGREDO')->assertSee('Arquivo de restauração');
        // Senha trocada aparece como mudança, mas escondida.
        $this->envia($t, $ini.str_replace('SEGREDO3', 'SEGREDO4', $seg), '/copia/0/1');
        $this->assertSame(1, Evento::where('tipo', 'config_alterada')->count());
        $n = Copia::latest('id')->first();
        $this->get("/copias/{$n->id}")->assertOk()->assertSee('O que mudou')->assertSee('password=***')->assertDontSee('SEGREDO');
        $this->get($d->link())->assertOk()->assertSee('O roteador envia a cópia toda noite')->assertDontSee('Copiar agora');
        $this->como('tecnico');
        $this->get("/copias/{$c->id}/sistema")->assertForbidden();
    }

    public function test_envio_a_cada_cinco_minutos(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        [$d, $t] = $this->roteador('mikrotik', ['direto_min' => 5]);
        $this->envia($t, $this->ros());
        $this->travel(5)->minutes();
        $this->artisan('sj:verificar');
        $d->refresh();
        $this->assertSame(['online', 0], [$d->situacao(), $d->falhas]);
        // Sem a lista do DHCP desta vez, vale a anterior; lista vazia de verdade apaga.
        $sem = preg_replace('/^lease.*\n/m', '', $this->ros());
        $this->envia($t, $sem);
        $this->assertSame('pc-ana', $d->fresh()->dados['dhcp'][0]['nome']);
        $this->envia($t, str_replace("\nfim", "\nlease_ok\nfim", $sem));
        $this->assertArrayNotHasKey('dhcp', $d->fresh()->dados);
        foreach (range(1, 10) as $i) {
            $this->travel(1)->minutes();
            $this->artisan('sj:verificar');
        }
        $this->assertSame('offline', $d->fresh()->situacao());
    }

    public function test_junto_com_o_servidor(): void
    {
        $m = Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $this->c->id, 'identificador' => str_repeat('a', 64), 'token_hash' => hash('sha256', str_repeat('t', 64)), 'nome' => 'SRV', 'tipo' => 'servidor', 'sistema' => 'windows', 'versao_app' => '1.16.0', 'visto_em' => now()])->fresh();
        [$d, $t] = $this->roteador('mikrotik', ['maquina_id' => $m->id, 'int_usuario' => 'sj', 'int_senha' => 'x', 'integracao' => 'routeros']);
        $app = function (array $det, bool $ok = true) use ($d) {
            $this->app['cache']->flush();

            return $this->withToken(str_repeat('t', 64))->postJson('http://localhost/api/v1/status', ['versao_app' => '1.16.0', 'nome' => 'SRV', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]], 'verificacoes' => [['id' => $d->id, 'ok' => $ok, 'ms' => 2]], 'detalhes' => [['id' => $d->id] + $det]])->assertOk();
        };
        // O servidor ainda não consegue ler: vale o direto, sem aviso de erro.
        $this->envia($t, $this->ros());
        $app(['erro' => 'senha recusada']);
        $d->refresh();
        $this->assertNull($d->erro_integracao);
        $this->assertSame('hAP ax3', $d->dados['modelo']);
        // O servidor lê: ele manda.
        $app(['dados' => ['modelo' => 'pelo app', 'cpu' => 3]])->assertJsonPath('alvos.0.integracao', 'routeros');
        $this->envia($t, $this->ros());
        $this->assertSame('pelo app', $d->fresh()->dados['modelo']);
        // O servidor desligou: o direto assume e o roteador continua no ar.
        $this->travel(5)->minutes();
        $this->envia($t, $this->ros());
        $this->assertSame('hAP ax3', $d->fresh()->dados['modelo']);
        $this->artisan('sj:verificar');
        $this->assertSame('online', $d->fresh()->situacao());
        // O envio direto parou, mas o servidor segue lendo.
        $this->travel(12)->minutes();
        $app(['dados' => ['modelo' => 'pelo app']]);
        $this->artisan('sj:verificar');
        $this->assertSame('media', Incidente::where('tipo', 'direto')->whereNull('resolvido_em')->sole()->severidade);
        $this->assertSame(0, Incidente::where('tipo', 'offline')->where('dispositivo_id', $d->id)->count());
        $this->como('admin');
        $this->get($d->link())->assertOk()->assertSee('Envio direto');
        $this->delete("/dispositivos/{$d->id}/direto")->assertSessionHas('remover');
        $this->assertSame(0, Incidente::where('tipo', 'direto')->whereNull('resolvido_em')->count());
        // Sem senha no cadastro, o app só confere se o roteador responde.
        $d->update(['int_senha' => null]);
        LeituraDireta::novaChave($d);
        $app([])->assertJsonPath('alvos.0.integracao', '');
    }

    public function test_instaladores(): void
    {
        config(['app.url' => 'https://painel.teste']);
        foreach (['mikrotik', 'pfsense', 'opnsense'] as $tipo) {
            [$d, $t] = $this->roteador($tipo, ['fazer_backup' => true]);
            $s = $this->withToken($t)->get('http://localhost/api/v1/direto/instalar')->assertOk()->getContent();
            if ($tipo === 'mikrotik') {
                $this->assertStringContainsString('check-certificate=yes-without-crl', $s);
                $this->assertStringContainsString('yes-without-crl', LeituraDireta::comando($d, $t));
                $this->assertDoesNotMatchRegularExpression('/@[A-Z]+@|#7#/', $s);

                continue;
            }
            $f = tempnam(sys_get_temp_dir(), 'sj');
            file_put_contents($f, $s);
            exec('sh -n '.escapeshellarg($f).' 2>&1', $o, $r);
            unlink($f);
            $this->assertSame(0, $r, implode("\n", $o));
            preg_match_all('/file_put_contents\("([a-z.-]+)", gzinflate\(base64_decode\("([^"]+)"/', $s, $l, PREG_SET_ORDER);
            $arq = array_column($l, 2, 1);
            $this->assertSame("Authorization: Bearer $t\n", gzinflate(base64_decode($arq['chave'])));
            $this->assertStringContainsString("'https://painel.teste/api/v1/direto'", gzinflate(base64_decode($arq['enviar.sh'])));
            // No modo direto, a leitura do pfSense nunca vem com a troca de link ligada.
            $this->assertStringNotContainsString('$trocar = true', gzinflate(base64_decode($arq['leitura.php'])));
        }
        $this->withToken('errado')->get('http://localhost/api/v1/direto/instalar')->assertUnauthorized();
        config(['app.url' => 'http://painel.teste', 'sj.credenciais_sem_https' => false]);
        $this->como('admin');
        $this->post("/dispositivos/{$d->id}/direto")->assertSessionHasErrors('direto');
    }
}

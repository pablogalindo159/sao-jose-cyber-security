<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Comando;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\PfSense;
use App\Services\Vulnerabilidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PfSenseVpnTest extends TestCase
{
    use RefreshDatabase;

    private Maquina $m;

    private Cliente $c;

    private string $t;

    protected function setUp(): void
    {
        parent::setUp();
        // Fora do horário comercial, a VPN gera alerta: o teste não pode depender da hora em que roda.
        $this->travelTo(now()->setTime(10, 0));
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $x = CodigoAtivacao::gerarTexto();
        CodigoAtivacao::create(['cliente_id' => $this->c->id, 'hash' => CodigoAtivacao::hashDe($x), 'final' => 'AAAA', 'limite_usos' => 1, 'expira_em' => now()->addDay()]);
        $r = $this->postJson('/api/v1/ativar', ['codigo' => $x, 'identificador' => str_repeat('a', 64), 'nome' => 'SRV', 'sistema' => 'windows', 'tipo' => 'servidor', 'versao_app' => '1.6.0']);
        $this->t = $r->json('token');
        $this->m = Maquina::where('uuid', $r->json('uuid'))->sole();
        $this->m->update(['inventario' => ['rede' => [['nome' => 'e', 'ips' => ['192.168.0.10', 'fe80::1', '200.1.1.1']]]]]);
    }

    private function como(string $papel = 'admin'): static
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();

        return $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function form(array $x = []): array
    {
        return $x + ['cliente_id' => $this->c->id, 'nome' => 'Firewall', 'tipo' => 'pfsense', 'ip' => '192.168.0.1', 'maquina_id' => $this->m->id, 'integracao' => 'pfsense', 'int_senha' => 'senha-do-admin', 'fazer_backup' => '1'];
    }

    private function contato(Dispositivo $d, array $dados, ?string $erro = null)
    {
        $this->app['cache']->flush();

        return $this->withToken($this->t)->postJson('https://localhost/api/v1/status', ['versao_app' => '1.6.0', 'nome' => 'SRV', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]],
            'detalhes' => [['id' => $d->id, 'cert' => str_repeat('b', 64), 'erro' => $erro] + ($erro ? [] : ['dados' => $dados])]])->assertOk();
    }

    private function abertos(): array
    {
        return Incidente::whereNull('resolvido_em')->orderBy('id')->pluck('titulo')->all();
    }

    public function test_chave_so_de_leitura(): void
    {
        $r = $this->como()->post('/dispositivos', $this->form());
        $d = Dispositivo::sole();
        $r->assertRedirect("/dispositivos/{$d->id}/chave");
        $this->assertStringStartsWith(PfSense::PREFIXO, $d->int_senha);
        $this->assertTrue($d->fazer_backup);
        $h = $this->como()->get("/dispositivos/{$d->id}/chave")->assertOk()->assertSee('from=&quot;192.168.0.10&quot;', false)->assertDontSee($d->int_senha)->assertDontSee('senha-do-admin');
        $l = PfSense::linha($d, ['192.168.0.10']);
        $this->assertStringContainsString(e($l), $h->getContent());
        $this->assertStringStartsWith('restrict,from="192.168.0.10",command="', $l);
        $this->assertStringNotContainsString("\n", $l);
        preg_match("/base64_decode\('([^']+)'/", $l, $x);
        $this->assertStringContainsString("comando nao permitido", gzinflate(base64_decode($x[1])));
        $this->como('tecnico')->get("/dispositivos/{$d->id}/chave")->assertForbidden();
        // Salvar de novo mantém a chave; trocar o endereço gera outra.
        $k = $d->int_senha;
        $this->como()->put('/dispositivos/'.$d->id, $this->form(['nome' => 'FW']));
        $this->assertSame($k, $d->fresh()->int_senha);
        $this->contato($d, ['cpu' => 5])->assertJsonPath('alvos.0.integracao', 'pfsense')->assertJsonPath('alvos.0.senha', $k)->assertJsonPath('alvos.0.usuario', 'admin');
        $this->como()->put('/dispositivos/'.$d->id, $this->form(['ip' => '192.168.0.2']));
        $this->assertNotSame($k, $d->fresh()->int_senha);
        $this->como()->put('/dispositivos/'.$d->id, $this->form(['ip' => '192.168.0.2', 'int_usuario' => 'a b;c']))->assertSessionHasErrors('int_usuario');
        $this->artisan('sj:copias');
        $this->assertSame(1, Comando::where('tipo', 'backup')->count());
    }

    public function test_alertas_e_historico_de_acesso(): void
    {
        $this->como()->post('/dispositivos', $this->form());
        $d = Dispositivo::sole();
        $ini = now()->subHour()->timestamp;
        $ana = ['servidor' => 'Func', 'tipo' => 'OpenVPN', 'nome' => 'ana', 'ip' => '200.1.2.3', 'ip_vpn' => '10.8.0.2', 'desde' => $ini, 'rx' => 1048576, 'tx' => 5];
        $bom = ['ovpn_lido' => true, 'gateways' => [['nome' => 'WAN', 'ip' => '8.8.8.8', 'ok' => true, 'ms' => 1, 'perda' => 0], ['nome' => 'WAN2', 'ip' => '9.9.9.9', 'ok' => true, 'ms' => 1, 'perda' => 0]],
            'ovpn' => [['nome' => 'Func', 'papel' => 'servidor', 'ativo' => true], ['nome' => 'Matriz', 'papel' => 'cliente', 'ativo' => true]], 'ovpn_usuarios' => [$ana], 'certificados' => [['nome' => 'Servidor', 'dias' => 200]]];
        $this->contato($d, $bom);
        $this->assertSame([], $this->abertos());

        $ruim = $bom;
        $ruim['gateways'][1]['ok'] = $ruim['ovpn'][0]['ativo'] = $ruim['ovpn'][1]['ativo'] = false;
        $ruim['certificados'][0]['dias'] = 10;
        $this->travel(1)->minutes();
        $this->contato($d, $ruim);
        $this->assertSame(['Certificado da VPN Servidor vence em 10 dia(s)'], $this->abertos());
        $this->travel(1)->minutes();
        // O começo oscila alguns segundos: continua o mesmo acesso.
        $ruim['ovpn_usuarios'][0]['desde'] = $ini + 20;
        $this->contato($d, $ruim);
        $this->assertEqualsCanonicalizing(['Certificado da VPN Servidor vence em 10 dia(s)', 'Link fora do ar: WAN2', 'Servidor OpenVPN parado: Func', 'Túnel OpenVPN desconectado: Matriz'], $this->abertos());
        $this->assertSame(1, DB::table('vpn_sessoes')->count());
        $this->como()->get('/dispositivos/'.$d->id)->assertOk()->assertSee('WAN2')->assertSee('Desconectado')->assertSee('ana')->assertSee('Chave de leitura');
        $this->como()->get('/dispositivos?grupo=vpn')->assertOk()->assertSee('ana')->assertSee('Matriz');

        // Falha de leitura não encerra ninguém.
        $visto = now()->format('Y-m-d H:i:s');
        $this->travel(1)->minutes();
        $this->contato($d, [], 'sem conexão');
        $this->contato($d, ['cpu' => 1]);
        $this->assertNull(DB::table('vpn_sessoes')->value('fim'));
        // Túnel apagado e link normal: fecha tudo. Ana saiu; Beto entrou.
        $bom['ovpn'] = [$bom['ovpn'][0]];
        $bom['ovpn_usuarios'] = [['nome' => 'beto', 'desde' => now()->timestamp, 'ip' => 'x'] + $ana];
        $this->contato($d, $bom);
        $this->assertSame([], $this->abertos());
        $this->assertStringStartsWith($visto, DB::table('vpn_sessoes')->where('usuario', 'ana')->value('fim'));
        $this->assertNull(DB::table('vpn_sessoes')->where('usuario', 'beto')->value('ip'));

        $this->como()->get('/vpn/acessos')->assertOk()->assertSee('ana')->assertSee('beto')->assertSee('200.1.2.3');
        $this->como()->get('/vpn/acessos?usuario=AN')->assertSee('200.1.2.3')->assertDontSee('beto');
        $this->como()->get('/vpn/acessos?de=2020-01-01&ate=2020-01-02')->assertSee('Nenhum acesso');
        $this->assertStringContainsString('ana;"Cliente A";Firewall;Func;', $this->como()->get('/vpn/acessos/csv')->streamedContent());
        $this->como('visualizador')->get('/vpn/acessos')->assertForbidden();
        $this->travel(181)->days();
        $this->artisan('sj:limpar');
        $this->assertSame(0, DB::table('vpn_sessoes')->count());
    }

    public function test_analise_da_configuracao(): void
    {
        $x = '<?xml version="1.0"?><pfsense><system><webgui><protocol>http</protocol></webgui><ssh><enable>enabled</enable></ssh><user><name>admin</name><bcrypt-hash>zzz</bcrypt-hash></user></system>'
            .'<filter><rule><type>pass</type><interface>wan</interface><source><any></any></source><destination><network>wanip</network><port>80</port></destination></rule><rule><type>pass</type><interface>lan</interface><source><any></any></source><destination><any></any></destination></rule></filter>'
            .'<nat><rule><interface>wan</interface><source><any></any></source><destination><network>wanip</network><port>13389</port></destination><target>192.168.0.5</target><local-port>3389</local-port></rule></nat>'
            .'<openvpn><openvpn-server><mode>server_user</mode><description>Func</description><data_ciphers>AES-256-GCM,BF-CBC</data_ciphers><tls>SEGREDO</tls></openvpn-server></openvpn>'
            .'<installedpackages><miniupnpd><config><enable>on</enable></config></miniupnpd></installedpackages><snmpd><enable></enable><rocommunity>public</rocommunity></snmpd></pfsense>';
        $c = array_column(app(Vulnerabilidades::class)->opnsense($x, 'pfsense'), 'codigo');
        $this->assertEqualsCanonicalizing(['gui_http', 'ssh_senha', 'gestao_aberta', 'porta_perigosa', 'ovpn_senha', 'ovpn_cifra', 'upnp', 'snmp_publico'], $c);
        $this->assertSame([], app(Vulnerabilidades::class)->opnsense('<pfsense><system><webgui><protocol>https</protocol></webgui><ssh><enable>enabled</enable><sshdkeyonly>enabled</sshdkeyonly></ssh></system></pfsense>', 'pfsense'));
        $l = Vulnerabilidades::limpar($x);
        foreach (['SEGREDO', 'zzz'] as $s) {
            $this->assertStringNotContainsString($s, $l);
        }
        $this->assertStringContainsString('<type>pass</type>', $l);
    }
}

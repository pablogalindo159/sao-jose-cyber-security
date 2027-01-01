<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Comando;
use App\Models\Dispositivo;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\PfSense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LinksTest extends TestCase
{
    use RefreshDatabase;

    private Maquina $m;

    private Dispositivo $d;

    protected function setUp(): void
    {
        parent::setUp();
        $c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $this->m = Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $c->id, 'identificador' => str_repeat('a', 64), 'token_hash' => hash('sha256', str_repeat('t', 64)), 'nome' => 'SRV', 'tipo' => 'servidor', 'sistema' => 'windows', 'versao_app' => '1.15.0', 'visto_em' => now()]);
        $this->d = Dispositivo::create(['cliente_id' => $c->id, 'maquina_id' => $this->m->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '192.168.88.1', 'integracao' => 'routeros', 'permite_acoes' => true, 'link_down' => 300, 'link_up' => 150]);
    }

    private function como(string $papel): void
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function ler(array $links, ?array $desvio = null, string $v = '1.15.0'): void
    {
        $this->app['cache']->flush();
        $l = array_map(fn ($x) => ['id' => $x[0], 'nome' => $x[0], 'gateway' => '1.1.1.1', 'ok' => $x[1], 'uso' => $x[2], 'principal' => $x[3]], $links);
        $this->withToken(str_repeat('t', 64))->postJson('https://localhost/api/v1/status', ['versao_app' => $v, 'nome' => 'SRV', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]],
            'detalhes' => [['id' => $this->d->id, 'dados' => ['links' => $l] + ($desvio ? ['desvio' => $desvio] : [])]]])->assertOk();
    }

    private function abertos(): array
    {
        return Incidente::whereNull('resolvido_em')->orderBy('id')->pluck('titulo')->all();
    }

    public function test_avisa_queda_e_troca_para_o_reserva(): void
    {
        $bom = [['ether1', true, true, true], ['ether2', true, false, false]];
        $this->ler($bom);
        $this->assertSame([], $this->abertos());
        foreach ([1, 2] as $_) {
            $this->ler([['ether1', false, false, true], ['ether2', true, true, false]]);
        }
        // Um alerta só: a queda do principal já está nele.
        $this->assertSame(['Internet pelo link reserva: ether2. Principal: ether1'], $this->abertos());
        $this->assertSame('Passou de ether1 para ether2', Evento::where('tipo', 'link')->sole()->detalhe);
        $this->ler($bom);
        $this->assertSame([], $this->abertos());
        foreach ([1, 2] as $_) {
            $this->ler([['ether1', true, true, true], ['ether2', false, false, false]]);
        }
        $this->assertSame(['Link fora do ar: ether2'], $this->abertos());
        // Trocado pelo painel não é queda; desvio por uso vira evento.
        $dv = ['reserva' => 'ether2', 'excesso' => true, 'agora' => false, 'tudo' => true, 'parado' => false, 'sites' => 3];
        foreach ([1, 2] as $_) {
            $this->ler([['ether1', true, false, true], ['ether2', true, true, false]], $dv);
        }
        $this->assertSame([], $this->abertos());
        $this->ler($bom, ['tudo' => false, 'agora' => true] + $dv);
        $this->assertStringContainsString('Principal cheio', Evento::where('tipo', 'link')->latest('id')->first()->detalhe);
        $this->como('admin');
        $this->get($this->d->link())->assertOk()->assertSee('O principal está cheio')->assertSee('Usar este link')->assertSee('Remover do roteador');
        foreach ([1, 2] as $_) {
            $this->ler($bom, ['tudo' => false, 'parado' => true] + $dv);
        }
        $this->assertSame(['Desvio entre links parado: ether2 sem internet'], $this->abertos());
    }

    public function test_botao_e_balanceamento(): void
    {
        $this->ler([['ether1', true, true, true], ['ether2', true, false, false]]);
        $u = "/dispositivos/{$this->d->id}";
        $this->como('tecnico');
        $this->get($u)->assertOk()->assertSee('Links de internet')->assertDontSee('Usar este link');
        $this->post("$u/acao", ['tipo' => 'mikrotik_usar_link', 'interface' => 'ether2'])->assertForbidden();
        $this->post("$u/balanceamento", [])->assertForbidden();
        $this->como('admin');
        $this->post("$u/acao", ['tipo' => 'mikrotik_usar_link', 'interface' => 'ether9'])->assertSessionHasErrors('interface');
        $this->post("$u/acao", ['tipo' => 'opnsense_usar_link', 'interface' => 'ether2'])->assertForbidden();
        $this->post("$u/acao", ['tipo' => 'mikrotik_usar_link', 'interface' => 'ether2'])->assertSessionHasNoErrors();
        $this->assertSame(['interface' => 'ether2'], Comando::latest('id')->first()->parametros);
        $this->post("$u/acao", ['tipo' => 'mikrotik_usar_link', 'interface' => 'ether1'])->assertSessionHasNoErrors();
        $this->assertSame('1', Comando::latest('id')->first()->parametros['principal']);

        $b = ['reserva' => 'ether2', 'down' => 300, 'up' => 150, 'liga' => 90, 'volta' => 70, 'pesados' => ['video'], 'pcs' => "192.168.50.0/24\n192.168.0.9", 'fixos' => 'https://meu-erp.com.br/login'];
        foreach (['reserva' => 'ether1', 'volta' => 95, 'pcs' => 'abc', 'fixos' => 'x y"z', 'pesados' => ['nada']] as $k => $v) {
            $this->post("$u/balanceamento", [$k => $v] + $b)->assertSessionHasErrors();
        }
        $this->post("$u/balanceamento", ['pesados' => [], 'pcs' => ''] + $b)->assertSessionHasErrors('pesados');
        $this->post("$u/balanceamento", $b)->assertSessionHasNoErrors();
        $p = Comando::latest('id')->first()->parametros;
        $this->assertSame(['ether2', '300', '90', '192.168.50.0/24,192.168.0.9'], [$p['interface'], $p['down'], $p['liga'], $p['pcs']]);
        $this->assertStringContainsString('youtube.com', $p['pesados']);
        $this->assertStringContainsString('meu-erp.com.br', $p['fixos']);
        $this->assertStringContainsString('itau.com.br', $p['fixos']);
        foreach (explode(',', $p['pesados'].','.$p['fixos']) as $s) {
            $this->assertMatchesRegularExpression('/^([a-z0-9_-]{1,63}\.)+[a-z0-9-]{2,63}$/', $s);
        }
        $this->get($u)->assertOk()->assertSee('meu-erp.com.br');
        $this->post("$u/acao", ['tipo' => 'mikrotik_links_fim'])->assertSessionHasNoErrors();
        $this->assertNull($this->d->fresh()->balanceamento);
        $this->m->fresh()->update(['versao_app' => '1.14.0']);
        $this->post("$u/balanceamento", $b)->assertForbidden();
        $this->post("$u/acao", ['tipo' => 'mikrotik_usar_link', 'interface' => 'ether2'])->assertSessionHasErrors('interface');
    }

    /** O script do pfSense, com as funções dele imitadas. */
    private function pf(string $pedido, array $estado, bool $trocar = true): array
    {
        $tmp = sys_get_temp_dir().'/pf'.getmypid();
        @mkdir($tmp);
        $php = preg_replace('/^<\?php\s*/', '', file_get_contents(resource_path('pfsense/leitura.php')));
        $php = str_replace('/cf/conf/', $tmp.'/', $trocar ? str_replace('$trocar = false;', '$trocar = true;', $php) : $php);
        $fakes = <<<'PHP'
        $F = getenv('SJ_TMP').'/estado.json';
        $E = json_decode(file_get_contents($F), true);
        function salva() { global $E, $F; file_put_contents($F, json_encode($E)); }
        function config_get_path($p, $d = null) { global $E; $x = $E['cfg']; foreach (array_filter(explode('/', $p)) as $k) { $x = $x[$k] ?? null; } return $x ?? $d; }
        function config_set_path($p, $v) { global $E; [$a, $b] = explode('/', $p); $E['cfg'][$a][$b] = $v; }
        function write_config($t) { salva(); }
        function return_gateways_status($n) { global $E; return array_map(fn ($g) => ['status' => $g['ok'] ? 'online' : 'down'], $E['gw']); }
        function return_gateways_array($d) { global $E; return array_map(fn ($g) => ['interface' => $g['if'], 'friendlyifdescr' => $g['if'], 'gateway' => $g['ip'], 'ipprotocol' => 'inet'], $E['gw']); }
        function setup_gateways_monitor() {} function filter_configure() {}
        function system_routing_configure() { global $E; $p = $E['cfg']['gateways']['defaultgw4']; foreach ($E['cfg']['gateways']['gateway_group'] ?? [] as $g) { if ($g['name'] === $p) { foreach ([1, 2] as $t) { foreach ($g['item'] as $i) { [$n, $x] = explode('|', $i); if ($x == $t && $E['gw'][$n]['ok']) { $E['rota'] = $n; salva(); return; } } } } } $E['rota'] = $p ?: array_key_first($E['gw']); salva(); }
        PHP;
        // A rota atual vem do comando "route": aqui, de um arquivo.
        $php = str_replace("(string) shell_exec('/sbin/route -n get -inet default 2>/dev/null')", '(function () { global $E; $g = $E["gw"][$E["rota"]]; return "gateway: {$g["ip"]}\n interface: {$g["if"]}\n"; })()', $php);
        if ($estado) {
            file_put_contents("$tmp/estado.json", json_encode($estado));
            @unlink("$tmp/sj_link.json");
        }
        file_put_contents("$tmp/s.php", "<?php\n$fakes\n$php");
        $s = (string) shell_exec('SJ_TMP='.escapeshellarg($tmp).' SSH_ORIGINAL_COMMAND='.escapeshellarg($pedido).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg("$tmp/s.php").' 2>/dev/null');

        return [json_decode(substr($s, 3), true), json_decode(file_get_contents("$tmp/estado.json"), true)];
    }

    public function test_script_do_pfsense_troca_e_volta(): void
    {
        $gw = ['WAN1' => ['if' => 'vtnet0', 'ip' => '1.1.1.1', 'ok' => true], 'WAN2' => ['if' => 'vtnet1', 'ip' => '2.2.2.2', 'ok' => true], 'VPN' => ['if' => 'ovpnc1', 'ip' => '10.0.0.1', 'ok' => true]];
        $e = ['gw' => $gw, 'rota' => 'WAN1', 'cfg' => ['gateways' => ['defaultgw4' => 'FAILOVER', 'gateway_group' => [['name' => 'FAILOVER', 'item' => ['WAN1|1|address', 'WAN2|2|address']]]], 'filter' => ['rule' => [['gateway' => 'WAN2'], ['type' => 'pass']]]]];
        [$r] = $this->pf('dados', $e);
        $this->assertSame([['WAN1', true, true], ['WAN2', false, false]], array_map(fn ($l) => [$l['id'], $l['uso'], $l['principal']], $r['links']));
        $this->assertSame(1, $r['regras_gw']);
        // Sem permissão, a mesma chave recusa.
        $this->assertNull($this->pf('link WAN2', $e, false)[0]);
        $this->assertNull($this->pf('link WAN2; reboot', $e)[0]);
        $this->assertSame('link não encontrado no pfSense', $this->pf('link VPN', $e)[0]['erro']);
        [$r, $d] = $this->pf('link WAN2', $e);
        $this->assertSame([['ok' => true], 'WAN2', 'SJ_LINK'], [$r, $d['rota'], $d['cfg']['gateways']['defaultgw4']]);
        [$r] = $this->pf('dados', []);
        $this->assertSame([false, true], array_column($r['links'], 'principal'));
        // Volta: devolve exatamente o que havia.
        [$r, $d] = $this->pf('link WAN1', []);
        $this->assertSame([true, 'WAN1', $e['cfg']], [$r['ok'], $d['rota'], $d['cfg']]);
        $e['gw']['WAN2']['ok'] = false;
        $this->assertSame('este link está fora do ar', $this->pf('link WAN2', $e)[0]['erro']);
    }

    public function test_chave_do_pfsense_so_troca_com_permissao(): void
    {
        $d = Dispositivo::create(['cliente_id' => $this->d->cliente_id, 'maquina_id' => $this->m->id, 'nome' => 'PF', 'tipo' => 'pfsense', 'ip' => '192.168.0.1', 'integracao' => 'pfsense', 'int_senha' => PfSense::novaChave()]);
        $x = function () use ($d) {
            preg_match("/base64_decode\('([^']+)'/", PfSense::linha($d->fresh(), ['192.168.0.10']), $m);

            return gzinflate(base64_decode($m[1]));
        };
        $this->assertStringContainsString('$trocar = false;', $x());
        $d->update(['permite_acoes' => true]);
        $this->assertStringContainsString('$trocar = true;', $x());
    }
}

<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\Zabbix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZabbixTest extends TestCase
{
    use RefreshDatabase;

    private Maquina $m;

    private Dispositivo $d;

    private array $chamadas = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $this->m = Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $c->id, 'identificador' => str_repeat('a', 64), 'token_hash' => str_repeat('b', 64), 'nome' => 'SRV', 'tipo' => 'servidor', 'sistema' => 'windows', 'versao_app' => '1.2.0', 'visto_em' => now()]);
        $this->d = Dispositivo::create(['cliente_id' => $c->id, 'maquina_id' => $this->m->id, 'nome' => 'Switch', 'tipo' => 'switch', 'ip' => '10.0.0.2']);
        Cache::flush();
    }

    private function ligar(array $respostas = []): void
    {
        Ajuste::gravar(['zbx_ativo' => '1', 'zbx_motor' => '1', 'zbx_url' => 'http://zbx', 'zbx_token' => 't']);
        $this->falso($respostas);
    }

    private function falso(array $respostas): void
    {
        $this->chamadas = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($r) use ($respostas) {
            $this->chamadas[] = [$r['method'], $r['params']];
            $x = $respostas[$r['method']] ?? [];
            $x = $x instanceof \Closure ? $x($r['params']) : $x;

            return Http::response($x instanceof \Exception ? ['error' => ['data' => $x->getMessage()]] : ['result' => $x]);
        });
    }

    private function como(string $papel = 'admin'): void
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => 'U', 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    public function test_leituras_vao_uma_vez_so_e_erro_nao_perde_o_ponto(): void
    {
        $this->ligar(['history.push' => fn ($p) => ['response' => 'success', 'data' => array_fill(0, count($p), ['itemid' => '1'])]]);
        $t = now()->setTimestamp(intdiv(now()->timestamp, 600) * 600 - 1200);
        foreach ([10, 30] as $v) {
            DB::table('metricas')->insert(['maquina_id' => $this->m->id, 'cpu' => $v, 'memoria' => 50, 'disco' => 60, 'registrado_em' => $t->copy()->addSeconds($v)]);
        }
        DB::table('disponibilidade')->insert(['dispositivo_id' => $this->d->id, 'inicio' => $t, 'total' => 10, 'ok' => 9, 'soma_ms' => 90, 'com_ms' => 9]);
        $z = app(Zabbix::class);
        $this->assertSame(5, $z->enviar());
        $p = collect($this->chamadas)->firstWhere(0, 'history.push')[1];
        $this->assertEquals(['host' => "sj-m-{$this->m->id}", 'key' => 'sj.cpu', 'value' => '20', 'clock' => $t->timestamp + 599], $p[0]);
        $this->assertSame(0, $z->enviar());
        Ajuste::gravar(['zbx_cursor' => (string) $t->timestamp]);
        $this->falso(['history.push' => new \Exception('fora')]);
        $this->assertThrows(fn () => $z->enviar(), \RuntimeException::class, 'Zabbix: fora');
        $this->assertSame((string) $t->timestamp, Ajuste::ler('zbx_cursor'));
        $this->falso(['template.get' => new \Exception('fora')]);
        $this->artisan('sj:zabbix')->assertFailed();
        $this->assertSame((string) $t->timestamp, Ajuste::ler('zbx_cursor'));
        $this->assertStringContainsString('Zabbix:', Ajuste::ler('zbx_estado'));
    }

    public function test_alerta_volta_no_equipamento_certo_e_sem_repetir_queda(): void
    {
        $t = fn ($id, $h, $d) => ['triggerid' => $id, 'description' => $d, 'priority' => '3', 'hosts' => [['host' => $h, 'name' => 'x']]];
        $this->ligar(['trigger.get' => [$t('1', "sj-m-{$this->m->id}", 'Disco enche'), $t('2', "sj-d-{$this->d->id}", 'Unavailable by ICMP ping'), $t('3', 'sj-d-999', 'Removido'), $t('4', "sj-d-{$this->d->id}", 'Porta com erro')]]);
        $this->artisan('sj:conectores');
        $this->assertSame([['zbx:1', $this->m->id, null], ['zbx:4', null, $this->d->id]], Incidente::orderBy('id')->get()->map(fn ($i) => [$i->chave_aberta, $i->maquina_id, $i->dispositivo_id])->all());
    }

    public function test_historico_previsao_e_leituras_na_tela(): void
    {
        $this->como('visualizador');
        $this->get("/maquinas/{$this->m->uuid}/historico")->assertNotFound();
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertDontSee('/historico');
        $itens = [['itemid' => '5', 'name' => 'Disco mais cheio', 'key_' => 'sj.disco', 'units' => '%']];
        $pontos = array_map(fn ($h) => ['itemid' => '5', 'clock' => (string) (intdiv(time(), 3600) * 3600 - $h * 3600), 'num' => '6', 'value_avg' => (string) (80 - $h / 24)], range(0, 480));
        $this->ligar(['item.get' => $itens, 'trend.get' => $pontos]);
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertSee('/historico');
        $this->get("/maquinas/{$this->m->uuid}/historico")->assertOk()->assertSee('Disco mais cheio')->assertSee('<b>20 dias</b>', false);
        $this->get("/maquinas/{$this->m->uuid}/historico?dias=5")->assertSessionHasErrors('dias');
        $this->assertNull(Zabbix::previsao(array_fill(0, 100, 70.0), 30));
        $this->d->forceFill(['zbx_modelo' => 'Switch by SNMP'])->save();
        $this->falso(['item.get' => fn ($p) => isset($p['selectValueMap']) ? [['name' => 'Porta 1 <b>', 'key_' => 'x', 'lastvalue' => '1500000', 'lastclock' => '1800000000', 'units' => 'bps', 'state' => '0', 'error' => '', 'value_type' => '3', 'valuemap' => []], ['name' => 'Estado', 'key_' => 'y', 'lastvalue' => '1', 'lastclock' => '1800000000', 'units' => '', 'state' => '0', 'error' => '', 'value_type' => '3', 'valuemap' => ['mappings' => [['type' => '0', 'value' => '1', 'newvalue' => 'up']]]]] : []]);
        $this->get("/dispositivos/{$this->d->id}/historico")->assertOk()->assertSee('1,5 Mbps')->assertSee('up')->assertDontSee('Porta 1 <b>', false);
        $this->falso(['item.get' => new \Exception('caiu')]);
        $this->get("/dispositivos/{$this->d->id}/historico")->assertOk()->assertSee('não respondeu');
    }

    public function test_formulario_guarda_modelo_e_troca_de_ip_apaga_comunidade(): void
    {
        $this->como();
        $x = ['nome' => 'Switch', 'tipo' => 'switch', 'ip' => '10.0.0.2', 'maquina_id' => $this->m->id];
        $u = "/dispositivos/{$this->d->id}";
        $this->get("$u/editar")->assertOk()->assertDontSee('Leituras avançadas');
        $this->ligar(['template.get' => [['templateid' => '9', 'name' => 'TP-LINK by SNMP']]]);
        $this->get("$u/editar")->assertOk()->assertSee('TP-LINK by SNMP');
        $this->put($u, $x + ['zbx_modelo' => 'Inventado', 'zbx_comunidade' => 'c'])->assertSessionHasErrors('zbx_modelo');
        $this->put($u, $x + ['zbx_modelo' => 'TP-LINK by SNMP', 'zbx_comunidade' => 'segredo'])->assertSessionHasNoErrors();
        $this->assertSame('segredo', $this->d->fresh()->zbx_comunidade);
        $this->assertStringNotContainsString('segredo', DB::table('dispositivos')->value('zbx_comunidade'));
        $this->put($u, $x + ['zbx_modelo' => 'TP-LINK by SNMP', 'zbx_comunidade' => ''])->assertSessionHasNoErrors();
        $this->assertSame('segredo', $this->d->fresh()->zbx_comunidade);
        $this->put($u, ['ip' => '10.0.0.3', 'zbx_modelo' => 'TP-LINK by SNMP', 'zbx_comunidade' => ''] + $x)->assertSessionHasNoErrors();
        $this->assertNull($this->d->fresh()->zbx_comunidade);
        $this->get('/configuracoes')->assertOk()->assertSee('Motor de análise')->assertDontSee('segredo');
    }

    public function test_historico_fica_90_dias(): void
    {
        $this->ligar(['template.get' => [['templateid' => '1', 'host' => 'SJ Maquina'], ['templateid' => '2', 'host' => 'SJ Dispositivo']], 'templategroup.get' => [['groupid' => '3']], 'hostgroup.create' => ['groupids' => ['4']], 'history.push' => ['data' => []]]);
        $this->artisan('sj:zabbix')->assertSuccessful();
        $hk = fn () => collect($this->chamadas)->where(0, 'housekeeping.update')->pluck(1)->all();
        $this->assertSame(['14d', '90d'], [$hk()[0]['hk_history'], $hk()[0]['hk_trends']]);
        $this->assertSame(['90d'], collect($this->chamadas)->where(0, 'item.create')->pluck('1.trends')->unique()->values()->all());
        $this->artisan('sj:zabbix');
        $this->assertCount(1, $hk());
        $this->como();
        $this->get("/maquinas/{$this->m->uuid}/historico?dias=730")->assertSessionHasErrors('dias');
    }

    public function test_graficos_so_para_quem_entrou(): void
    {
        $this->get('/graficos/acesso')->assertRedirect('/entrar');
        $this->como('visualizador');
        $this->get('/graficos')->assertNotFound();
        $this->get('/graficos/acesso')->assertNotFound();
        config(['sj.graficos' => true]);
        $this->get('/graficos/acesso')->assertNoContent()->assertHeader('X-WEBAUTH-USER', 'visualizador@x.com')->assertHeader('X-WEBAUTH-ROLE', 'Viewer');
        $this->get('/graficos?painel=sjcyber-longo')->assertOk()->assertSee('/motor-graficos/d/sjcyber-geral', false);
        $this->get('/graficos?de=x')->assertSessionHasErrors('de');
        $this->como('admin');
        $this->get('/graficos/acesso')->assertHeader('X-WEBAUTH-ROLE', 'Editor');
        // Entrou com a senha, mas ainda não passou pelo 2FA.
        $this->withSession(['2fa_ok' => null])->get('/graficos/acesso')->assertRedirect();
    }
}

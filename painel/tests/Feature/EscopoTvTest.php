<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Tv;
use App\Models\User;
use App\Services\Avaliador;
use App\Services\Escopo;
use App\Services\Resumo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EscopoTvTest extends TestCase
{
    use RefreshDatabase;

    private array $x = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(10, 5));
        foreach (['Alfa' => ['Norte', 'Sul'], 'Beta' => ['Unica']] as $c => $us) {
            $k = $this->x[$c] = Cliente::create(['nome' => $c, 'ativo' => true, 'autorizado_em' => now()]);
            foreach ($us as $n => $u) {
                $un = $this->x[$u] = $k->unidades()->create(['nome' => $u, 'central' => $n === 0]);
                $this->x["pc$u"] = Maquina::forceCreate(['uuid' => Str::uuid(), 'cliente_id' => $k->id, 'unidade_id' => $un->id, 'nome' => "PC-$u", 'identificador' => hash('sha256', $u), 'token_hash' => hash('sha256', "t$u"),
                    'tipo' => 'servidor', 'sistema' => 'windows', 'versao_app' => '1.16.0', 'visto_em' => now(), 'atual' => ['cpu' => 10, 'memoria' => 20, 'disco' => 30]]);
                $this->x["rb$u"] = Dispositivo::create(['cliente_id' => $k->id, 'unidade_id' => $un->id, 'nome' => "RB-$u", 'tipo' => 'mikrotik', 'ip' => '192.168.0.1', 'integracao' => 'routeros', 'verificado_em' => now(), 'respondeu_em' => now()]);
                Incidente::create(['cliente_id' => $k->id, 'maquina_id' => $this->x["pc$u"]->id, 'tipo' => 'x', 'severidade' => 'media', 'titulo' => "Alerta-$u", 'categoria' => 'monitoramento', 'aberto_em' => now()]);
                Evento::create(['cliente_id' => $k->id, 'maquina_id' => $this->x["pc$u"]->id, 'tipo' => 'login_falha', 'usuario' => "ev-$u", 'ip' => '203.0.113.9', 'quantidade' => 3, 'ocorrido_em' => now()]);
            }
        }
    }

    private function como(string $papel = 'admin'): static
    {
        $u = User::firstOrCreate(['email' => "$papel@x.com"], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);

        return $this;
    }

    public function test_escolha_vale_em_todas_as_telas(): void
    {
        $this->como();
        $listas = ['/maquinas' => 'PC-', '/dispositivos?grupo=redes' => 'RB-', '/incidentes' => 'Alerta-', '/seguranca' => 'ev-', '/atualizacoes' => 'PC-', '/arquivos' => 'PC-', '/' => 'Alerta-'];
        foreach ($listas as $u => $p) {
            $this->get($u)->assertOk()->assertSee($p.'Norte')->assertSee($p.'Sul')->assertSee($p.'Unica');
        }
        $this->post('/ver', ['alvo' => 'c:'.$this->x['Alfa']->id, 'volta' => '/maquinas?tipo=servidor'])->assertRedirect('/maquinas?tipo=servidor');
        foreach ($listas as $u => $p) {
            $this->get($u)->assertOk()->assertSee($p.'Norte')->assertSee($p.'Sul')->assertDontSee($p.'Unica');
        }
        $this->post('/ver', ['alvo' => 'u:'.$this->x['Sul']->id])->assertRedirect('/');
        foreach ($listas as $u => $p) {
            $this->get($u)->assertOk()->assertSee($p.'Sul')->assertDontSee($p.'Norte')->assertDontSee($p.'Unica');
        }
        foreach (['/backup', '/externo', '/dns', '/racks', '/contratos', '/relatorios', '/protecao', '/vpn/acessos', '/dispositivos?grupo=vpn', '/unidades', '/clientes', '/tvs', '/incidentes/novo', '/dispositivos/novo', '/buscar?q=PC', '/ia', '/configuracoes'] as $u) {
            $this->get($u)->assertOk();
        }
        // Atalho de outra empresa vale só naquela página.
        $this->get('/maquinas?cliente='.$this->x['Beta']->id)->assertSee('PC-Unica')->assertDontSee('PC-Sul');
        $this->get('/maquinas')->assertSee('PC-Sul')->assertDontSee('PC-Unica');
        // A página de um equipamento abre mesmo fora da escolha.
        $this->get($this->x['pcUnica']->link())->assertOk()->assertSee('PC-Unica');
        $this->post('/ver', ['alvo' => 'todos']);
        $this->get('/maquinas')->assertSee('PC-Unica')->assertSee('PC-Norte');
    }

    public function test_critico_fora_da_escolha_continua_avisando(): void
    {
        $this->como('visualizador');
        Incidente::create(['cliente_id' => $this->x['Beta']->id, 'tipo' => 'y', 'severidade' => 'critica', 'titulo' => 'Caiu', 'categoria' => 'monitoramento', 'aberto_em' => now()]);
        $this->get('/')->assertDontSee('fora de');
        $this->post('/ver', ['alvo' => 'c:'.$this->x['Alfa']->id]);
        $this->get('/incidentes')->assertSee('Há 1 alerta crítico')->assertSee('fora de Alfa');
        $this->post('/ver', ['alvo' => 'c:'.$this->x['Beta']->id]);
        $this->get('/incidentes')->assertDontSee('fora de Beta')->assertSee('Caiu');
    }

    public function test_alerta_do_local_aparece_so_na_filial_dele(): void
    {
        $a = app(Avaliador::class);
        $c = $this->x['Alfa']->id;
        $a->abrirChave("local:$c:1", ['cliente_id' => $c], 'local', 'critica', 'Norte sem internet', 'monitoramento', $this->x['Norte']->id);
        $a->abrirChave("geral:$c", ['cliente_id' => $c], 'geral', 'alta', 'Aviso da empresa', 'monitoramento');
        $v = fn ($u) => (new Escopo($this->x['Alfa'], $this->x[$u]))->em(Incidente::query())->pluck('titulo')->sort()->values()->all();
        $this->assertSame(['Alerta-Norte', 'Aviso da empresa', 'Norte sem internet'], $v('Norte'));
        $this->assertSame(['Alerta-Sul', 'Aviso da empresa'], $v('Sul'));
    }

    public function test_escolha_invalida_e_volta_para_fora(): void
    {
        $this->como();
        $this->post('/ver', ['alvo' => 'c:999999'])->assertNotFound();
        $this->post('/ver', ['alvo' => 'x'])->assertSessionHasErrors('alvo');
        foreach (['https://mau.com', '//mau.com', '/\\mau.com', "/\nLocation"] as $v) {
            $this->post('/ver', ['alvo' => 'todos', 'volta' => $v])->assertRedirect('/');
        }
        $this->post('/ver', ['alvo' => 'u:'.$this->x['Sul']->id]);
        $this->x['Alfa']->update(['ativo' => false]);
        $this->get('/')->assertOk()->assertSee('Você está vendo')->assertSee('Todos os clientes');
        $this->get('/?periodo=7d')->assertOk();
        $this->get('/?periodo=ano')->assertSessionHasErrors('periodo');
    }

    public function test_tv_so_com_o_link_e_so_o_que_foi_escolhido(): void
    {
        $this->como('tecnico')->get('/tvs')->assertForbidden();
        $this->post('/tvs', ['nome' => 'x', 'mostra' => 'todos'])->assertForbidden();
        $this->como()->get('/painel-tv')->assertOk()->assertSee('Alerta-Norte')->assertSee('Alerta-Unica');
        $this->post('/tvs', ['nome' => 'x', 'mostra' => 'c:'.$this->x['Beta']->id.':'.$this->x['Sul']->id])->assertNotFound();
        $chave = function (string $m) {
            $this->post('/tvs', ['nome' => 'TV', 'mostra' => $m])->assertSessionHasNoErrors();

            return basename(session('tv_nova'));
        };
        $emp = $chave('c:'.$this->x['Alfa']->id);
        $fil = $chave('c:'.$this->x['Alfa']->id.':'.$this->x['Sul']->id);
        $this->assertMatchesRegularExpression('/^[a-z2-9]{12}$/', $emp);
        $this->assertDatabaseMissing('tvs', ['chave_hash' => $emp]);
        $this->assertDatabaseHas('auditoria', ['acao' => 'Link de TV criado']);
        auth()->logout();
        $this->flushSession();

        $r = $this->get("/tv/$emp")->assertOk()->assertSee('Alerta-Norte')->assertSee('Alerta-Sul')->assertDontSee('Alerta-Unica')->assertDontSee('Beta')->assertDontSee('ev-');
        $this->assertStringContainsString('noindex', $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        // Nem o nome das outras filiais aparece na TV de uma loja.
        $h = $this->getJson("/tv/$fil/dados?vez=3")->assertOk()->assertJsonPath('versao', config('sj.versao'))->json('html');
        $this->assertStringContainsString('Alerta-Sul', $h);
        foreach (['Norte', 'Unica', 'Beta'] as $n) {
            $this->assertStringNotContainsString($n, $h);
        }
        // O link não abre o resto do painel nem aceita ?cliente=.
        $this->get('/')->assertRedirect('/entrar');
        $this->get('/painel-tv')->assertRedirect('/entrar');
        $this->assertStringNotContainsString('Unica', $this->getJson("/tv/$fil/dados?cliente=".$this->x['Beta']->id)->json('html'));
        $this->post("/tv/$fil")->assertStatus(405);
        $this->get('/tv/abcdefghjkmn')->assertNotFound();

        $this->como()->delete('/tvs/'.Tv::where('unidade_id', $this->x['Sul']->id)->value('id'))->assertRedirect('/tvs');
        $this->getJson("/tv/$fil/dados")->assertNotFound();
        $this->x['Alfa']->update(['ativo' => false]);
        $this->get("/tv/$emp")->assertNotFound();
        // Apagar o cliente não pode transformar o link dele em "todos os clientes".
        DB::table('incidentes')->delete();
        DB::table('eventos')->delete();
        DB::table('dispositivos')->delete();
        DB::table('maquinas')->delete();
        DB::table('unidades')->where('cliente_id', $this->x['Alfa']->id)->delete();
        DB::table('clientes')->where('id', $this->x['Alfa']->id)->delete();
        $this->assertSame(0, Tv::count());
    }

    public function test_tv_avisa_critico_e_abre_vazia(): void
    {
        $this->como();
        $i = Incidente::create(['cliente_id' => $this->x['Beta']->id, 'tipo' => 'y', 'severidade' => 'critica', 'titulo' => '<script>x</script>', 'categoria' => 'seguranca', 'aberto_em' => now()]);
        $r = $this->getJson('/painel-tv/dados')->assertOk()->assertJsonPath('criticos', [$i->id]);
        $this->assertStringNotContainsString('<script>x', $r->json('html'));
        $this->assertStringContainsString('1 ameaça grave', $r->json('html'));
        $v = Cliente::create(['nome' => 'Vazio', 'ativo' => true]);
        $this->post('/ver', ['alvo' => 'c:'.$v->id]);
        $this->get('/')->assertOk()->assertSee('Nenhuma filial cadastrada');
        $this->get('/painel-tv')->assertOk()->assertSee('Tudo funcionando');
        $this->post('/ver', ['alvo' => 'u:'.$v->unidades()->create(['nome' => 'Nova'])->id]);
        $this->get('/')->assertOk()->assertSee('Nada cadastrado nesta filial');
        $this->get('/painel-tv')->assertOk();
    }

    public function test_cada_link_do_mikrotik_tem_a_propria_medida(): void
    {
        $d = $this->x['rbNorte'];
        $lk = fn ($id, $uso) => ['nome' => strtoupper($id)." ($id)", 'id' => $id, 'gateway' => '', 'ok' => true, 'uso' => $uso, 'principal' => $uso];
        $if = fn ($n, $b) => ['nome' => $n, 'rx' => 1, 'tx' => 1, 'rx_bps' => $b, 'tx_bps' => 1e6];
        foreach ([100e6, 200e6] as $b) {
            app(Avaliador::class)->receberDados($d, ['links' => [$lk('ether2', true), $lk('ether1', false)], 'interfaces' => [$if('ether1', 5e6), $if('ether2', $b), $if('bridge', 9e9)]]);
        }
        $d->save();
        $this->assertSame(2, DB::table('trafego_links')->count());
        $this->como('tecnico')->post("/dispositivos/{$d->id}/velocidades", ['vel' => [['down' => 400, 'up' => 200], ['down' => '', 'up' => '']]])->assertSessionHasNoErrors();
        $this->assertSame(['ether2' => ['down' => 400, 'up' => 200]], $d->fresh()->link_vel);
        $l = (new Resumo(new Escopo($this->x['Alfa'], $this->x['Norte']), new \App\Services\Panorama))->internet()->first()['links'];
        $this->assertSame(['ETHER2', 150.0, 400], [$l[0]['nome'], $l[0]['agora'], $l[0]['contratado']]);
        $this->assertSame(['ETHER1', 5.0, null], [$l[1]['nome'], $l[1]['agora'], $l[1]['contratado']]);
        $this->post('/ver', ['alvo' => 'u:'.$this->x['Norte']->id]);
        $this->get('/')->assertSee('150 Mbps de 400 contratados')->assertSee('ETHER1');
        $this->flushSession();
        $this->como('visualizador')->post("/dispositivos/{$d->id}/velocidades", ['vel' => [['down' => 1]]])->assertForbidden();
    }

    public function test_computador_desligado_a_noite_nao_derruba_a_filial(): void
    {
        $this->x['pcNorte']->forceFill(['tipo' => 'estacao', 'avisar_offline' => false, 'visto_em' => now()->subHours(8)])->save();
        $this->x['pcSul']->forceFill(['visto_em' => now()->subHours(8)])->save();
        $us = (new \App\Services\Panorama)->clientes()->firstWhere('nome', 'Alfa')->unidades->pluck('estado', 'nome');
        $this->assertSame('online', $us['Norte']);
        $this->assertSame('atencao', $us['Sul']);
        $this->x['rbSul']->update(['falhas' => 5]);
        $this->assertSame('offline', (new \App\Services\Panorama)->clientes()->firstWhere('nome', 'Alfa')->unidades->pluck('estado', 'nome')['Sul']);
    }
}

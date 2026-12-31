<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Dispositivo;
use App\Models\DnsServidor;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\BloqueioSites;
use App\Services\Relatorio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BloqueioTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    private Maquina $m;

    private string $t;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        [$this->m, $this->t] = $this->maquina($this->c, 'a');
    }

    private function maquina(Cliente $c, string $id): array
    {
        $x = CodigoAtivacao::gerarTexto();
        CodigoAtivacao::create(['cliente_id' => $c->id, 'hash' => CodigoAtivacao::hashDe($x), 'final' => 'AAAA', 'limite_usos' => 1, 'expira_em' => now()->addDay()]);
        $r = $this->postJson('/api/v1/ativar', ['codigo' => $x, 'identificador' => str_repeat($id, 64), 'nome' => 'SRV-'.$id, 'sistema' => 'windows', 'tipo' => 'estacao', 'versao_app' => '1.2.0']);

        return [Maquina::where('uuid', $r->json('uuid'))->sole(), $r->json('token')];
    }

    private function como(string $papel): User
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);

        return $u;
    }

    private function api(string $m, string $u, array $d = [], ?string $t = null)
    {
        $this->app['cache']->flush();

        return $this->withToken($t ?? $this->t)->json($m, "/api/v1/$u", $d);
    }

    private function contato(?array $dns = null)
    {
        return $this->api('POST', 'status', ['versao_app' => '1.2.0', 'nome' => 'SRV', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]]] + ($dns ? ['dns' => $dns] : []))->assertOk();
    }

    private function ligar(): DnsServidor
    {
        $this->como('tecnico');
        $this->post('/dns', ['maquina_id' => $this->m->id])->assertSessionHasNoErrors();

        return DnsServidor::sole();
    }

    private const GRUPO = ['nome' => 'Todos', 'registro' => 'bloqueios', 'categorias' => ['apostas', 'social']];

    public function test_configuracao_chega_ao_app_e_muda_de_versao(): void
    {
        $this->contato()->assertJsonPath('dns', null);
        $this->api('POST', 'dns/config')->assertNotFound();
        $s = $this->ligar();
        $v = $this->contato()->json('dns.versao');
        $this->assertSame($v, $this->contato()->json('dns.versao'));
        $this->api('POST', 'dns/config')->assertOk()->assertJsonPath('versao', $v)->assertJsonPath('grupos.0.registro', 'bloqueios')->assertJsonPath('acima.0', '1.1.1.2')->assertJsonPath('categorias.apostas.dominios.0', 'bet.br');
        $g = $s->grupos->first();
        $this->put("/dns/{$s->id}/grupos/{$g->id}", self::GRUPO + ['bloqueados' => "https://www.Exemplo.com.br/pagina?x=1\nação.com.br", 'permitidos' => 'instagram.com',
            'livre_categorias' => ['social', 'video'], 'livre_dias' => [1, 2], 'livre_de' => '12:00', 'livre_ate' => '13:00'])->assertSessionHasNoErrors();
        $r = $this->api('POST', 'dns/config')->assertJsonPath('grupos.0.bloqueados', ['exemplo.com.br', idn_to_ascii('ação.com.br')])->assertJsonPath('grupos.0.livre.categorias', ['social'])->assertJsonPath('grupos.0.livre.dias', [1, 2]);
        $this->assertNotSame($v, $r->json('versao'));
        $this->post("/dns/{$s->id}/site", ['site' => 'instagram.com', 'acao' => 'bloquear'])->assertSessionHasNoErrors();
        $this->assertSame([[], true], [$g->fresh()->permitidos, in_array('instagram.com', $g->fresh()->bloqueados)]);
        foreach (['com.br', 'x', 'http://', 'a b"c'] as $ruim) {
            $this->post("/dns/{$s->id}/site", ['site' => $ruim, 'acao' => 'bloquear'])->assertSessionHasErrors('site');
        }
        [, $outro] = $this->maquina($this->c, 'b');
        $this->api('POST', 'dns/config', [], $outro)->assertNotFound();
        $this->put("/dns/{$s->id}", [])->assertSessionHasNoErrors();
        $this->contato()->assertJsonPath('dns', null);
    }

    public function test_grupos_por_aparelho_e_dominio_interno(): void
    {
        $s = $this->ligar();
        $u = "/dns/{$s->id}/grupos";
        $this->post($u, ['nome' => 'Caixas'] + self::GRUPO)->assertSessionHasErrors('faixas');
        $this->post($u, ['nome' => 'Caixas', 'faixas' => '192.168.0.999'] + self::GRUPO)->assertSessionHasErrors('faixas');
        $this->post($u, ['nome' => 'Caixas', 'faixas' => "192.168.0.50\n192.168.10.0/24"] + self::GRUPO)->assertSessionHasNoErrors();
        [$geral, $caixas] = $s->fresh()->grupos;
        $this->delete("$u/{$geral->id}")->assertStatus(422);
        $this->contato(['ok' => true, 'enderecos' => ['192.168.0.10'], 'versao' => 'x']);
        $this->put("/dns/{$s->id}", ['ativo' => 1, 'internos' => 'empresa.local 192.168.0.5', 'acima' => '9.9.9.9 8.8.8.8'])->assertSessionHasNoErrors();
        $this->put("/dns/{$s->id}", ['ativo' => 1, 'internos' => 'empresa.local 192.168.0.10'])->assertSessionHasErrors('internos');
        $this->put("/dns/{$s->id}", ['ativo' => 1, 'internos' => 'empresa.local'])->assertSessionHasErrors('internos');
        $this->api('POST', 'dns/config')->assertJsonPath('internos.0.servidor', '192.168.0.5')->assertJsonPath('acima', ['9.9.9.9', '8.8.8.8'])->assertJsonPath('grupos.1.faixas.1', '192.168.10.0/24');
        foreach (['/dns', "/dns/{$s->id}", "$u/novo", "$u/{$caixas->id}", "$u/{$geral->id}"] as $x) {
            $this->get($x)->assertOk();
        }
        $this->get("/dns/{$s->id}")->assertSee('dns-server=192.168.0.10,192.168.0.1', false)->assertSee('Funcionando');
        $this->get("/dns/{$s->id}?srv=10.0.0.1%3B/system")->assertSessionHasErrors('srv');
        // Regras copiadas para outro cliente.
        [$m2] = $this->maquina(Cliente::create(['nome' => 'B', 'autorizado_em' => now(), 'ativo' => true]), 'c');
        $this->post('/dns', ['maquina_id' => $m2->id, 'copiar' => $s->id])->assertSessionHasNoErrors();
        $s2 = DnsServidor::where('maquina_id', $m2->id)->sole();
        $this->assertSame(['Todos', 'Caixas'], $s2->grupos->pluck('nome')->all());
        $this->get("/dns/{$s2->id}/grupos/{$caixas->id}")->assertNotFound();
        $this->delete("$u/{$caixas->id}")->assertRedirect();
        $this->assertSame(1, $s->grupos()->count());
    }

    public function test_registro_de_tudo_so_com_aviso_e_por_administrador(): void
    {
        $s = $this->ligar();
        $g = $s->grupos->first();
        $u = "/dns/{$s->id}/grupos/{$g->id}";
        $itens = ['itens' => [['hora' => now()->timestamp, 'ip' => '192.168.0.20', 'dominio' => 'youtube.com', 'categoria' => '', 'n' => 5], ['hora' => now()->timestamp, 'ip' => '192.168.0.20', 'dominio' => 'blaze.bet.br', 'categoria' => 'apostas', 'n' => 2],
            ['hora' => now()->subYear()->timestamp, 'ip' => '192.168.0.20', 'dominio' => 'velho.com', 'categoria' => 'apostas', 'n' => 2], ['hora' => now()->timestamp, 'ip' => '192.168.0.20', 'dominio' => 'x.com', 'categoria' => 'inventada', 'n' => 2]]];
        $this->put($u, ['registro' => 'tudo'] + self::GRUPO)->assertForbidden();
        $this->get("/dns/{$s->id}/acessos")->assertForbidden();
        $this->post("/dns/{$s->id}/aviso", ['dns_aviso_em' => '2026-01-01'])->assertForbidden();
        $this->como('admin');
        $this->put($u, ['registro' => 'tudo'] + self::GRUPO)->assertSessionHasErrors('registro');
        $this->api('POST', 'dns/registros', $itens)->assertOk();
        $this->assertSame(['blaze.bet.br'], DB::table('dns_acessos')->pluck('dominio')->all());
        $this->post("/dns/{$s->id}/aviso", ['dns_aviso_em' => now()->subDay()->toDateString()])->assertSessionHasNoErrors();
        $this->put($u, ['registro' => 'tudo'] + self::GRUPO)->assertSessionHasNoErrors();
        $this->api('POST', 'dns/config')->assertJsonPath('grupos.0.registro', 'tudo');
        $this->api('POST', 'dns/registros', $itens)->assertOk();
        $this->assertEquals(4, DB::table('dns_acessos')->where('dominio', 'blaze.bet.br')->value('total'));
        Dispositivo::create(['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '192.168.0.1', 'dados' => ['dhcp' => [['ip' => '192.168.0.20', 'nome' => 'NOTE-ANA', 'mac' => 'x']]]]);
        $this->get("/dns/{$s->id}/acessos")->assertOk()->assertSee('NOTE-ANA')->assertSee('youtube.com')->assertSee('blaze.bet.br');
        $this->post("/dns/{$s->id}/aparelhos", ['ip' => '192.168.0.20', 'nome' => 'Recepção'])->assertSessionHasNoErrors();
        $this->get("/dns/{$s->id}/acessos?ip=192.168.0.20")->assertOk()->assertSee('Recepção')->assertDontSee('NOTE-ANA');
        $this->get("/dns/{$s->id}/acessos?ip=192.168.0.99")->assertOk()->assertSee('Nenhum registro');
        $this->assertStringStartsWith('%PDF', $this->get("/dns/{$s->id}/acessos/pdf")->assertOk()->getContent());
        $this->assertSame(4, DB::table('auditoria')->where('acao', 'Relatório de sites consultado')->count());
        // O relatório mensal do cliente traz só totais.
        $q = '?cliente='.$this->c->id.'&inicio='.now()->toDateString().'&fim='.now()->toDateString();
        $this->get('/relatorios/ver'.$q)->assertOk()->assertSee('Sites bloqueados')->assertDontSee('blaze.bet.br')->assertDontSee('youtube.com');
        // Aviso retirado: volta a registrar só bloqueios.
        $this->post("/dns/{$s->id}/aviso", [])->assertSessionHasNoErrors();
        $this->api('POST', 'dns/config')->assertJsonPath('grupos.0.registro', 'bloqueios');
        $this->travel(31)->days();
        $this->artisan('sj:limpar');
        $this->assertSame(0, DB::table('dns_acessos')->count());
        $this->delete("/dns/{$s->id}")->assertRedirect('/dns');
        $this->assertSame(0, DB::table('dns_grupos')->count());
    }

    public function test_alerta_quando_o_dns_para(): void
    {
        $s = $this->ligar();
        $ruim = ['ok' => false, 'erro' => 'Porta 53 ocupada', 'enderecos' => [], 'versao' => 'x'];
        foreach (range(1, 4) as $_) {
            $this->contato($ruim);
        }
        $this->assertSame(0, Incidente::count());
        $this->contato($ruim);
        $this->assertSame(['alta', 'Bloqueio de sites com problema: Porta 53 ocupada'], [Incidente::sole()->severidade, Incidente::sole()->titulo]);
        $this->get("/dns/{$s->id}")->assertSee('Porta 53 ocupada');
        $this->contato(['ok' => true, 'enderecos' => ['10.0.0.2'], 'versao' => 'x']);
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        $this->travel(10)->minutes();
        $this->artisan('sj:verificar');
        $this->assertSame('critica', Incidente::latest('id')->first()->severidade);
    }

    public function test_listas_sao_filtradas_e_erro_mantem_a_anterior(): void
    {
        $s = $this->ligar();
        $corpo = "# comentario\n0.0.0.0 0.0.0.0\n0.0.0.0 google.com\n0.0.0.0 WWW.Aposta1.com # x\nlixo\n0.0.0.0 com.br\n".collect(range(2, 300))->map(fn ($i) => "0.0.0.0 aposta$i.com")->join("\n");
        Http::fake(fn () => Http::response($corpo));
        $this->artisan('sj:listas --faltando')->assertSuccessful()->run();
        $this->assertNull(DB::table('dns_listas')->where('categoria', 'apostas')->value('erro'));
        $l = DB::table('dns_listas')->where('categoria', 'apostas')->first();
        $this->assertSame(600, $l->total);
        $t = gzdecode(Storage::disk('local')->get("listas/{$l->hash}.gz"));
        $this->assertStringContainsString("aposta1.com\n", $t);
        $this->assertStringNotContainsString('google', $t);
        $this->assertStringNotContainsString("\ncom.br", $t);
        $this->assertFalse(DB::table('dns_listas')->where('categoria', 'pirataria')->exists());
        $this->api('POST', 'dns/config')->assertJsonPath('categorias.apostas.lista', $l->hash);
        $r = $this->api('GET', "dns/listas/{$l->hash}")->assertOk();
        $this->assertSame($l->hash, hash('sha256', $r->streamedContent()));
        $this->api('GET', 'dns/listas/'.str_repeat('a', 64))->assertNotFound();
        $this->travel(1)->day();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response("0.0.0.0 so-uma.com\n")]);
        $this->artisan('sj:listas');
        $n = DB::table('dns_listas')->where('categoria', 'apostas')->first();
        $this->assertSame($l->hash, $n->hash);
        $this->assertStringContainsString('menor que o esperado', $n->erro);
        $this->assertCount(0, array_filter(Storage::disk('local')->files('listas'), fn ($f) => ! str_ends_with($f, '.gz')));
    }

    public function test_visualizador_nao_altera(): void
    {
        $s = $this->ligar();
        $this->como('visualizador');
        $this->get("/dns/{$s->id}")->assertOk()->assertDontSee('id="rede"', false);
        $this->post("/dns/{$s->id}/site", ['site' => 'a.com', 'acao' => 'bloquear'])->assertForbidden();
        $this->put("/dns/{$s->id}", [])->assertForbidden();
    }
}

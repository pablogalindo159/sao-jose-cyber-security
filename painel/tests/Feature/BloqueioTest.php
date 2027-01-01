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

    private function semPorteiro(string $modo): DnsServidor
    {
        $this->como('tecnico');
        $this->post('/dns', ['modo' => $modo, 'local' => (string) $this->c->id])->assertSessionHasNoErrors()->assertRedirect();

        return DnsServidor::where('modo', $modo)->sole();
    }

    public function test_em_cada_pc_so_os_escolhidos_recebem(): void
    {
        $s = $this->semPorteiro('pc');
        $g = $s->grupos->first();
        [$m2, $t2] = $this->maquina($this->c, 'b');
        [$alheia] = $this->maquina(Cliente::create(['nome' => 'B', 'autorizado_em' => now(), 'ativo' => true]), 'c');
        $this->contato()->assertJsonPath('dns', null);
        $this->get("/dns/{$s->id}/grupos/{$g->id}")->assertOk()->assertSee('SRV-b')->assertDontSee('Golpes e vírus');
        $u = "/dns/{$s->id}/grupos/{$g->id}";
        $d = ['nome' => 'Caixas', 'registro' => 'bloqueios', 'categorias' => ['social', 'video'], 'bloqueados' => 'jogo.com', 'permitidos' => 'business.facebook.com', 'maquinas' => [$this->m->id, $alheia->id]];
        $this->put($u, ['categorias' => ['perigosos']] + $d)->assertSessionHasErrors('categorias.0');
        $this->put($u, ['registro' => 'tudo'] + $d)->assertSessionHasErrors('registro');
        $this->put($u, $d)->assertSessionHasNoErrors();
        $this->assertNull($alheia->fresh()->dns_grupo_id);
        $v = $this->contato()->json('dns.versao');
        $this->assertNotNull($v);
        $this->api('POST', 'dns/config')->assertJsonPath('versao', $v)->assertJsonPath('modo', 'pc')->assertJsonPath('sem_doh', true)->assertJsonPath('grupos.0.bloqueados', ['jogo.com'])
            ->assertJsonPath('categorias.social.lista', '')->assertJsonFragment(['instagram.com']);
        $this->api('POST', 'dns/config', [], $t2)->assertNotFound();
        // Situação e registro ficam no computador, mesmo que o IP mude.
        $this->contato(['ok' => true, 'enderecos' => ['127.0.0.53'], 'versao' => $v]);
        $this->m->fresh()->update(['versao_app' => '1.11.0']);
        $this->api('POST', 'dns/registros', ['itens' => [['hora' => now()->timestamp, 'ip' => '127.0.0.1', 'dominio' => 'instagram.com', 'categoria' => 'social', 'n' => 3]]])->assertOk();
        $this->assertSame('pc-'.$this->m->id, DB::table('dns_acessos')->value('ip'));
        $this->get("/dns/{$s->id}")->assertOk()->assertSee('Bloqueando')->assertSee('1 de 1 PCs')->assertDontSee('id="rede"', false);
        $this->get('/dns')->assertOk()->assertSee('Em cada PC');
        foreach (range(1, 5) as $_) {
            $this->contato(['ok' => false, 'erro' => 'regra da empresa', 'enderecos' => []]);
        }
        $this->assertSame('media', Incidente::sole()->severidade);
        $this->como('admin');
        $this->get("/dns/{$s->id}/acessos?ip=pc-{$this->m->id}")->assertOk()->assertSee('SRV')->assertSee('instagram.com');
        $this->assertStringStartsWith('%PDF', $this->get("/dns/{$s->id}/acessos/pdf")->assertOk()->getContent());
        $q = '?cliente='.$this->c->id.'&inicio='.now()->toDateString().'&fim='.now()->toDateString();
        $this->get('/relatorios/ver'.$q)->assertOk()->assertSee('Sites bloqueados');
        // Outro grupo leva o computador; o último grupo não sai.
        $this->delete($u)->assertStatus(422);
        $this->post("/dns/{$s->id}/grupos", ['nome' => 'Balcão', 'maquinas' => [$this->m->id]] + $d)->assertSessionHasNoErrors();
        $this->assertSame('Balcão', $s->grupos()->find($this->m->fresh()->dns_grupo_id)->nome);
        $this->put("$u", ['maquinas' => [$m2->id]] + $d)->assertSessionHasNoErrors();
        $this->assertNotNull($this->m->fresh()->dns_grupo_id);
        // Ligar de novo no mesmo cliente não duplica.
        $this->post('/dns', ['modo' => 'pc', 'local' => (string) $this->c->id])->assertRedirect("/dns/{$s->id}");
        $this->put("/dns/{$s->id}", [])->assertSessionHasNoErrors();
        $this->contato()->assertJsonPath('dns', null);
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        $this->delete("/dns/{$s->id}")->assertRedirect('/dns');
        $this->assertNull($this->m->fresh()->dns_grupo_id);
    }

    public function test_lista_para_o_roteador_em_cada_formato(): void
    {
        Storage::disk('local')->put('listas/'.str_repeat('a', 64).'.gz', gzencode("cassino.com\nbom.com\nsub.bom.com\n"));
        Storage::disk('local')->put('listas/'.str_repeat('b', 64).'.gz', gzencode("porno.com\n"));
        DB::table('dns_listas')->insert([['categoria' => 'apostas', 'hash' => str_repeat('a', 64), 'total' => 3], ['categoria' => 'adulto', 'hash' => str_repeat('b', 64), 'total' => 1]]);
        $ler = fn ($s) => $this->get(parse_url($s->endereco(), PHP_URL_PATH))->assertOk()->streamedContent();
        foreach (['opnsense' => ['*.instagram.com', '*.cassino.com', '*.porno.com'], 'pfsense' => ['instagram.com', 'cassino.com', 'porno.com'], 'mikrotik' => ['0.0.0.0 www.instagram.com', '0.0.0.0 cassino.com']] as $modo => $tem) {
            $s = $this->semPorteiro($modo);
            $this->get("/dns/{$s->id}")->assertOk()->assertSee('Falta ligar no roteador');
            $this->put("/dns/{$s->id}/grupos/{$s->grupos->first()->id}", ['nome' => 'Rede', 'registro' => 'nenhum', 'categorias' => ['adulto', 'apostas', 'social'], 'permitidos' => "bom.com\nfacebook.com", 'faixas' => '192.168.0.50'])->assertSessionHasNoErrors();
            $l = explode("\n", $ler($s));
            foreach ($tem as $x) {
                $this->assertContains($x, $l, $modo);
            }
            $this->assertStringNotContainsString('bom.com', implode("\n", $l));
            $this->assertNotContains($tem[0] === 'instagram.com' ? 'facebook.com' : '*.facebook.com', $l);
            $this->get("/dns/{$s->id}")->assertOk()->assertSee('Lista lida')->assertSee('192.168.0.50');
            $this->get("/dns/{$s->id}/grupos/novo")->assertNotFound();
            $this->get("/dns/{$s->id}/grupos/{$s->grupos->first()->id}")->assertOk();
            $this->put("/dns/{$s->id}", [])->assertSessionHasNoErrors();
            $this->assertStringNotContainsString('instagram', $ler($s));
        }
        $this->assertStringNotContainsString('porno.com', implode("\n", $l));
        $this->get('/api/v1/bloqueio/'.str_repeat('0', 48).'.txt')->assertNotFound();
        $this->post('/dns', ['modo' => 'pfsense', 'local' => '999'])->assertSessionHasErrors('local');
    }

    public function test_comandos_do_mikrotik(): void
    {
        $s = $this->semPorteiro('mikrotik');
        $g = $s->grupos->first();
        $g->update(['categorias' => ['social'], 'permitidos' => ['business.facebook.com']]);
        [$t, $d] = BloqueioSites::scriptNoRoteador($s->fresh(), '192.168.0.1', '192.168.0.0/24');
        $this->assertStringContainsString('name=instagram.com type=NXDOMAIN match-subdomain=yes', $t);
        $this->assertLessThan(strpos($t, 'name=facebook.com type=NXDOMAIN'), strpos($t, 'name=business.facebook.com type=FWD'));
        $this->assertStringNotContainsString('SJ-BLOQUEADOS', $t);
        $this->assertStringContainsString($s->endereco(), $t);
        $this->assertStringContainsString('/ip dns adlist remove', $d);
        $g->update(['faixas' => ['192.168.0.50'], 'categorias' => ['adulto']]);
        $s->update(['internos' => [['dominio' => 'empresa.local', 'servidor' => '192.168.0.5']]]);
        $t = BloqueioSites::scriptNoRoteador($s->fresh(), '192.168.0.1', '192.168.0.0/24')[0];
        $this->assertStringContainsString('list=SJ-BLOQUEADOS address=192.168.0.50', $t);
        $this->assertStringContainsString('src-address-list=!SJ-BLOQUEADOS dst-address=192.168.0.1', $t);
        $this->assertStringContainsString('servers=1.1.1.3', $t);
        $this->assertStringContainsString('name=empresa.local type=FWD forward-to=192.168.0.5', $t);
        $this->assertStringNotContainsString('dns-server=', $t);
        $this->get("/dns/{$s->id}?router=192.168.5.1")->assertOk()->assertSee('src-address=192.168.5.0/24', false)->assertSee('Em cada PC');
    }
}

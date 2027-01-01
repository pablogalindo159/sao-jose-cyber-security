<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Manutencao;
use App\Models\Maquina;
use App\Models\User;
use App\Services\Avaliador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ConfiabilidadeTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $this->tmp = sys_get_temp_dir().'/sj'.bin2hex(random_bytes(5));
        mkdir($this->tmp);
        config(['sj.versoes' => $this->tmp.'/versao.json', 'sj.copias' => $this->tmp]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmp.'/*'));
        rmdir($this->tmp);
        parent::tearDown();
    }

    private function maquina(string $nome, string $tipo = 'estacao', array $x = []): Maquina
    {
        return Maquina::forceCreate($x + ['uuid' => (string) str()->uuid(), 'cliente_id' => $this->c->id, 'identificador' => hash('sha256', $nome), 'token_hash' => hash('sha256', str_pad($nome, 64, 'x')), 'nome' => $nome, 'tipo' => $tipo, 'sistema' => 'windows', 'versao_app' => '1.11.0', 'visto_em' => now(), 'avisar_offline' => $tipo === 'servidor'])->fresh();
    }

    private function estado(Maquina $m, array $x = [], int $r = 200)
    {
        $this->app['cache']->flush();

        return $this->withToken(str_pad($m->nome, 64, 'x'))->postJson('/api/v1/status', $x + ['versao_app' => '1.11.0', 'nome' => $m->nome, 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]]])->assertStatus($r);
    }

    private function como(string $papel): void
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    public function test_aviso_insiste_e_usa_o_outro_canal(): void
    {
        Ajuste::gravar(['wa_ativo' => '1', 'wa_url' => 'https://evo.teste', 'wa_instancia' => 'i', 'wa_chave' => 'k', 'wa_destinos' => '5541999999999', 'mail_ativo' => '1', 'mail_destinos' => 'a@b.com', 'mail_severidade' => 'critica', 'mail_de' => 'x@y.com']);
        $fora = true;
        Http::fake(function () use (&$fora) {
            return $fora ? Http::response('fora', 500) : Http::response([]);
        });
        app(Avaliador::class)->abrir($this->maquina('A'), 'disco', 'alta', 'Disco cheio');
        $this->assertSame(['wa'], Aviso::pluck('canal')->all());
        foreach (range(1, 3) as $_) {
            $this->artisan('sj:avisar');
            $this->travel(2)->minutes();
        }
        $this->assertSame(['mail', 'wa'], Aviso::orderBy('canal')->pluck('canal')->all());
        $this->como('admin');
        $this->get('/')->assertOk()->assertSee('O WhatsApp não está entregando');
        $this->artisan('sj:avisar');
        $this->assertSame('enviado', Aviso::where('canal', 'mail')->value('estado'));
        $this->assertSame('pendente', Aviso::where('canal', 'wa')->value('estado'));
        $this->travel(3)->hours();
        $fora = false;
        $this->artisan('sj:avisar');
        $this->assertSame('enviado', Aviso::where('canal', 'wa')->value('estado'));
        $this->get('/')->assertDontSee('não está entregando');
        // Muitos acumulados saem todos, em mais de uma mensagem.
        foreach (range(1, 30) as $i) {
            Aviso::create(['canal' => 'wa', 'destino' => '55', 'texto' => "N$i ".str_repeat('x', 300)]);
        }
        Http::swap(new \Illuminate\Http\Client\Factory);
        $todo = '';
        Http::fake(function ($r) use (&$todo) {
            $todo .= $r['text'].' ';

            return Http::response([]);
        });
        $this->artisan('sj:avisar');
        foreach (range(1, 30) as $i) {
            $this->assertStringContainsString("N$i ", $todo);
        }
    }

    public function test_versao_nova_vai_primeiro_para_poucos(): void
    {
        $v = fn ($n) => file_put_contents($this->tmp.'/versao.json', json_encode(['windows-amd64' => ['versao' => $n, 'arquivo' => 'sjcyber.exe', 'sha256' => 'x', 'assinatura' => 'y']]));
        $v('1.12.0');
        $a = $this->maquina('A', 'estacao', ['piloto' => true]);
        $b = $this->maquina('B');
        $this->estado($b)->assertJsonPath('atualizacao', null);
        $this->estado($a)->assertJsonPath('atualizacao.versao', '1.12.0');
        $this->travel(25)->hours();
        // Ninguém usou ainda: não libera só pelo tempo.
        $this->estado($b)->assertJsonPath('atualizacao', null);
        $this->estado($a, ['versao_app' => '1.12.0'])->assertJsonPath('atualizacao', null);
        $this->estado($b)->assertJsonPath('atualizacao.versao', '1.12.0');
        // A próxima falha no de teste: para e avisa.
        $v('1.13.0');
        $this->estado($a, ['versao_app' => '1.12.0'])->assertJsonPath('atualizacao.versao', '1.13.0');
        $this->estado($a, ['versao_app' => '1.12.0', 'recusada' => '1.13.0'])->assertJsonPath('atualizacao', null);
        $this->assertSame('alta', Incidente::where('tipo', 'upd_app')->sole()->severidade);
        $this->travel(5)->days();
        $this->estado($b, ['versao_app' => '1.12.0'])->assertJsonPath('atualizacao', null);
        $this->como('tecnico');
        $this->post('/instalacao/versao', ['acao' => 'liberar'])->assertForbidden();
        $this->como('admin');
        $this->get('/instalacao')->assertOk()->assertSee('Parada')->assertSee('Tentar de novo');
        $this->post('/instalacao/versao', ['acao' => 'tentar', 'maquina_id' => $a->id])->assertSessionHasNoErrors();
        $this->estado($a, ['versao_app' => '1.12.0', 'recusada' => '1.13.0'])->assertJsonPath('atualizacao.forcar', true);
        $this->estado($a, ['versao_app' => '1.13.0']);
        $this->assertNotNull(Incidente::where('tipo', 'upd_app')->sole()->resolvido_em);
        $this->post('/instalacao/versao', ['acao' => 'liberar'])->assertSessionHasNoErrors();
        $this->estado($b, ['versao_app' => '1.12.0'])->assertJsonPath('atualizacao.versao', '1.13.0');
    }

    public function test_sem_computador_de_teste_o_sistema_escolhe_uma_estacao(): void
    {
        file_put_contents($this->tmp.'/versao.json', json_encode(['windows-amd64' => ['versao' => '1.12.0']]));
        $s = $this->maquina('S', 'servidor');
        $a = $this->maquina('A');
        $b = $this->maquina('B');
        $this->estado($s)->assertJsonPath('atualizacao', null);
        $this->estado($a)->assertJsonPath('atualizacao.versao', '1.12.0');
        $this->estado($b)->assertJsonPath('atualizacao', null);
    }

    public function test_queda_do_local_vira_um_incidente(): void
    {
        $u = $this->c->unidades()->create(['nome' => 'Loja 4']);
        $srv = $this->maquina('SRV', 'servidor', ['unidade_id' => $u->id]);
        $pcs = collect(['P1', 'P2', 'P3'])->map(fn ($n) => $this->maquina($n, 'estacao', ['unidade_id' => $u->id, 'avisar_offline' => true]));
        $outra = $this->maquina('OUTRA', 'servidor');
        // Uma só para, com as outras vivas: incidente dela.
        $this->travel(6)->minutes();
        Maquina::whereKeyNot($pcs[0]->id)->update(['visto_em' => now()]);
        $this->artisan('sj:verificar');
        $this->assertSame([$pcs[0]->id], Incidente::whereNull('resolvido_em')->pluck('maquina_id')->all());
        $this->estado($pcs[0]);
        // Cai o local inteiro, com segundos de diferença.
        $srv->fresh()->update(['visto_em' => now()->subSeconds(40)]);
        $this->travel(285)->seconds();
        $outra->fresh()->update(['visto_em' => now()]);
        $this->artisan('sj:verificar');
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->count());
        $this->travel(1)->minutes();
        $this->artisan('sj:verificar');
        $i = Incidente::whereNull('resolvido_em')->sole();
        $this->assertSame(['local', 'critica'], [$i->tipo, $i->severidade]);
        $this->assertStringContainsString('Loja 4 sem internet ou sem energia', $i->titulo);
        // Volta uma: fecha, e dá tempo para as outras.
        $pcs[1]->fresh()->update(['visto_em' => now()]);
        $this->artisan('sj:verificar');
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->count());
        $this->travel(6)->minutes();
        Maquina::whereIn('id', [$pcs[0]->id, $pcs[1]->id, $pcs[2]->id, $outra->id])->update(['visto_em' => now()]);
        $this->artisan('sj:verificar');
        $this->assertSame([$srv->id], Incidente::whereNull('resolvido_em')->pluck('maquina_id')->all());
    }

    public function test_equipamentos_parados_juntos_viram_um_incidente(): void
    {
        $u = $this->c->unidades()->create(['nome' => 'Filial']);
        $m = $this->maquina('V', 'servidor');
        $d = collect(['mikrotik', 'switch', 'impressora'])->map(fn ($t, $i) => Dispositivo::create(['cliente_id' => $this->c->id, 'unidade_id' => $u->id, 'maquina_id' => $m->id, 'nome' => $t, 'tipo' => $t, 'ip' => "10.0.0.$i"]));
        $t = fn (...$ok) => $this->estado($m, ['verificacoes' => $d->map(fn ($x, $i) => ['id' => $x->id, 'ok' => $ok[$i]])->all()]);
        foreach (range(1, 4) as $_) {
            $t(false, false, false);
        }
        $this->assertSame(['local_eq', 'critica'], [Incidente::sole()->tipo, Incidente::sole()->severidade]);
        $t(true, true, false);
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->where('tipo', 'local_eq')->count());
        $this->travel(5)->minutes();
        $t(true, true, false);
        $this->assertSame($d[2]->id, Incidente::whereNull('resolvido_em')->sole()->dispositivo_id);
        $t(true, true, true);
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->count());
    }

    public function test_manutencao_silencia_menos_seguranca(): void
    {
        $m = $this->maquina('SRV', 'servidor');
        $outra = $this->maquina('OUTRA', 'servidor', ['unidade_id' => $this->c->unidades()->create(['nome' => 'U'])->id]);
        $this->como('visualizador');
        $this->post("/clientes/{$this->c->id}/manutencao", ['horas' => 2])->assertForbidden();
        $this->como('tecnico');
        $alheio = Cliente::create(['nome' => 'B', 'autorizado_em' => now(), 'ativo' => true]);
        $this->post("/clientes/{$alheio->id}/manutencao", ['horas' => 2, 'maquina_id' => $m->id])->assertSessionHasErrors('maquina_id');
        $this->post("/clientes/{$this->c->id}/manutencao", ['horas' => 999])->assertSessionHasErrors('horas');
        $this->post("/clientes/{$this->c->id}/manutencao", ['horas' => 2, 'maquina_id' => $m->id, 'motivo' => 'Troca de HD'])->assertSessionHasNoErrors();
        $this->get($m->link())->assertOk()->assertSee('Troca de HD');
        $this->get($outra->link())->assertOk()->assertDontSee('Troca de HD');
        $this->get('/')->assertSee('Em manutenção até');
        $this->get("/clientes/{$this->c->id}")->assertOk()->assertSee('Troca de HD');
        $a = app(Avaliador::class);
        $this->assertFalse($a->abrir($m, 'disco', 'critica', 'Disco'));
        $this->assertTrue($a->abrir($outra, 'disco', 'critica', 'Disco'));
        $this->assertTrue($a->abrir($m, 'ransomware', 'critica', 'Ransomware', 'seguranca'));
        $this->delete('/manutencao/'.Manutencao::sole()->id)->assertSessionHasNoErrors();
        $this->assertTrue($a->abrir($m, 'disco', 'critica', 'Disco'));
        // Unidade e cliente inteiro.
        $this->post("/clientes/{$this->c->id}/manutencao", ['horas' => 1, 'unidade_id' => $outra->unidade_id])->assertSessionHasNoErrors();
        $this->assertFalse($a->abrir($outra, 'cpu', 'alta', 'x'));
        $this->assertTrue($a->abrir($m, 'cpu', 'alta', 'x'));
        $this->travel(61)->minutes();
        $this->assertTrue($a->abrir($outra, 'cpu', 'alta', 'x'));
        $this->post("/clientes/{$this->c->id}/manutencao", ['horas' => 1]);
        $this->assertFalse($a->abrir($m, 'memoria', 'alta', 'x'));
    }

    public function test_desligamento_inesperado_e_tela_azul(): void
    {
        $this->freezeSecond();
        $u = $this->c->unidades()->create(['nome' => 'Loja 4']);
        $a = $this->maquina('A', 'estacao', ['unidade_id' => $u->id]);
        $b = $this->maquina('B', 'servidor', ['unidade_id' => $u->id]);
        $q = fn ($m, $min, $x = []) => $this->estado($m, ['queda' => $x + ['em' => now()->subMinutes($min)->timestamp, 'botao' => false, 'aprox' => false]]);
        $q($a, 10, ['codigo' => '0x00000124']);
        $q($a, 10, ['codigo' => '0x00000124']);
        $i = Incidente::sole();
        $this->assertSame(['tela_azul', 'alta'], [$i->tipo, $i->severidade]);
        $this->assertStringContainsString('WHEA_UNCORRECTABLE_ERROR', $i->titulo);
        $this->estado($a, ['queda' => ['em' => 1, 'codigo' => '<b>']] + [], 422);
        // Energia: o primeiro abre só dele, o segundo mostra que foi o local.
        $this->travel(1)->day();
        $q($a, 10);
        $this->assertSame('media', Incidente::where('tipo', 'desligou')->sole()->severidade);
        $q($b, 11);
        $this->assertSame(0, Incidente::where('tipo', 'desligou')->whereNull('resolvido_em')->count());
        $this->assertStringContainsString('Queda de energia em Loja 4', Incidente::where('tipo', 'energia')->sole()->titulo);
        // Terceira vez na semana, sem contar a queda de energia: pode ser defeito.
        $this->travel(1)->day();
        $q($a, 50, ['botao' => true]);
        $this->assertSame(0, Incidente::where('tipo', 'defeito')->count());
        $q($a, 5, ['botao' => true]);
        $this->assertStringContainsString('3 vezes em 7 dias', Incidente::where('tipo', 'defeito')->sole()->titulo);
        $this->como('tecnico');
        $this->get($a->link())->assertOk()->assertSee('Desligamentos e telas azuis')->assertSee('Botão de ligar segurado');
        $this->get('/seguranca')->assertOk()->assertSee('Tela azul');
        $this->travel(8)->days();
        $this->artisan('sj:manutencao');
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->whereIn('tipo', ['desligou', 'tela_azul', 'defeito', 'energia'])->count());
    }

    public function test_disco_com_defeito(): void
    {
        $m = $this->maquina('SRV', 'servidor');
        $inv = function (array $d) use ($m) {
            $this->app['cache']->flush();
            $this->withToken(str_pad($m->nome, 64, 'x'))->postJson('/api/v1/inventario', ['discos_fisicos' => [$d + ['nome' => 'SSD X', 'serie' => 'S1', 'tamanho' => 500000000000, 'situacao' => 'ok']]])->assertOk();
        };
        $inv(['desgaste' => 12, 'temperatura' => 40, 'horas' => 1000, 'erros' => 0]);
        $this->assertSame(0, Incidente::count());
        $inv(['situacao' => 'falha']);
        $this->assertSame('critica', Incidente::sole()->severidade);
        $this->como('tecnico');
        $this->get($m->link())->assertOk()->assertSee('Vai falhar')->assertSee('SSD X');
        // Trocou o disco.
        $inv(['nome' => 'SSD Y', 'serie' => 'S2', 'desgaste' => 0, 'erros' => 1]);
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        $inv(['nome' => 'SSD Y', 'serie' => 'S2', 'erros' => 5]);
        $this->assertStringContainsString('aumentando (5)', Incidente::latest('id')->first()->titulo);
    }

    public function test_backup_do_painel_e_copia_fora(): void
    {
        $this->artisan('sj:copia-painel');
        $this->assertStringContainsString('não está ligado', Incidente::sole()->titulo);
        $n = 'sjcyber-20261231-0200.tar.gpg';
        file_put_contents("{$this->tmp}/$n", 'cifrado');
        file_put_contents("{$this->tmp}/ultimo.json", json_encode(['arquivo' => $n, 'sha256' => hash('sha256', 'cifrado'), 'em' => now()->timestamp]));
        $this->artisan('sj:copia-painel');
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        config(['sj.credenciais_sem_https' => true]);
        $m = $this->maquina('LOJA');
        $b = $this->maquina('B');
        $this->como('admin');
        $this->post('/configuracoes', ['grupo' => 'copia', 'copia_maquina' => $m->id])->assertSessionHasNoErrors();
        $this->estado($b)->assertJsonPath('copia', null);
        $this->estado($m)->assertJsonPath('copia.arquivo', $n);
        $this->withToken(str_pad('B', 64, 'x'))->getJson("/api/v1/copia/$n")->assertNotFound();
        $this->withToken(str_pad('LOJA', 64, 'x'))->getJson('/api/v1/copia/ultimo.json')->assertNotFound();
        $this->assertSame('cifrado', $this->withToken(str_pad('LOJA', 64, 'x'))->get("/api/v1/copia/$n")->assertOk()->streamedContent());
        $this->estado($m, ['copia' => ['arquivo' => $n, 'pasta' => 'C:\x\copias']]);
        $this->assertSame($n, Ajuste::ler('copia_arquivo'));
        $this->get('/configuracoes')->assertOk()->assertSee('Em dia')->assertSee('C:\x\copias');
        $this->travel(3)->days();
        $this->artisan('sj:copia-painel');
        $this->assertEqualsCanonicalizing(['painel_bkp', 'painel_copia'], Incidente::whereNull('resolvido_em')->pluck('tipo')->all());
        $this->get('/')->assertOk();
        $this->get('/incidentes')->assertOk()->assertSee('Backup deste painel');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Acesso;
use App\Models\Ajuste;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Comando;
use App\Models\Contrato;
use App\Models\Dispositivo;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Mensalidade;
use App\Models\User;
use App\Models\Vizinho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ModulosTest extends TestCase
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
        $r = $this->postJson('/api/v1/ativar', ['codigo' => $x, 'identificador' => str_repeat($id, 64), 'nome' => 'SRV-'.$id, 'sistema' => 'linux', 'tipo' => 'servidor', 'versao_app' => '1.0.0'])->assertCreated();

        return [Maquina::where('uuid', $r->json('uuid'))->first(), $r->json('token')];
    }

    private function enviar(array $extra = [], ?string $t = null, bool $https = true)
    {
        $this->app['cache']->flush();

        return $this->withToken($t ?? $this->t)->postJson(($https ? 'https' : 'http').'://localhost/api/v1/status', $extra + ['versao_app' => '1.0.0', 'nome' => 'SRV', 'cpu' => 10, 'memoria' => 40, 'ligada_ha' => 100, 'discos' => [['nome' => '/', 'total' => 1000, 'uso' => 50]]]);
    }

    private function como(string $papel = 'admin'): User
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);

        return $u;
    }

    private function disp(array $x = []): Dispositivo
    {
        return Dispositivo::create($x + ['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'integracao' => 'routeros', 'int_usuario' => 'monitor', 'int_senha' => 'segredo-x']);
    }

    public function test_senha_do_equipamento_fica_cifrada_e_so_sai_por_https(): void
    {
        $d = $this->disp();
        $this->assertStringNotContainsString('segredo-x', DB::table('dispositivos')->value('int_senha'));
        $this->enviar()->assertJsonPath('alvos.0.senha', 'segredo-x');
        $this->enviar([], null, false)->assertJsonPath('alvos.0.integracao', '')->assertDontSee('segredo-x');
        $this->como();
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertDontSee('segredo-x');
        $this->get("/dispositivos/{$d->id}/editar")->assertOk()->assertDontSee('segredo-x');
        // Trocar o IP sem digitar a senha de novo não pode levá-la para outro endereço.
        $this->put("/dispositivos/{$d->id}", ['nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.66', 'maquina_id' => $this->m->id, 'integracao' => 'routeros', 'int_usuario' => 'monitor'])->assertSessionHasNoErrors();
        $this->assertNull($d->fresh()->int_senha);
    }

    public function test_dados_do_mikrotik_aparecem_e_certificado_e_fixado(): void
    {
        $d = $this->disp(['permite_acoes' => true]);
        $cert = str_repeat('a', 64);
        $dados = ['cpu' => 17, 'memoria' => 75, 'ligado_ha' => 90000, 'versao' => 'RouterOS 7', 'interfaces' => [['nome' => 'ether1<b>', 'ativa' => true, 'rx' => 9e9, 'tx' => 5, 'rx_bps' => 8e6, 'tx_bps' => 1e6]],
            'peers' => [['nome' => 'Loja 2', 'interface' => 'wg', 'endpoint' => '', 'handshake_ha' => 40, 'rx' => 5, 'tx' => 5]], 'dhcp' => [['ip' => '10.0.0.9', 'mac' => 'aa:bb:cc:00:00:01', 'nome' => 'PC', 'estado' => 'bound']], 'logs' => ['x']];
        $this->enviar(['verificacoes' => [['id' => $d->id, 'ok' => true, 'ms' => 3]], 'detalhes' => [['id' => $d->id, 'cert' => $cert, 'dados' => $dados]]])->assertOk();
        $this->assertSame($cert, $d->fresh()->cert_fixado);
        $this->enviar(['detalhes' => [['id' => $d->id, 'cert' => str_repeat('b', 64), 'erro' => 'certificado mudou']]]);
        $this->assertSame($cert, $d->fresh()->cert_fixado);
        $this->assertEquals(8e6, DB::table('trafego')->value('rx'));
        $this->como();
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertSee('8,0 Mbps')->assertSee('Loja 2')->assertDontSee('ether1<b>', false);
        $this->get('/dispositivos?grupo=vpn')->assertOk()->assertSee('Loja 2')->assertSee('Conectado');
        // Outra máquina não consegue falar por este dispositivo.
        [, $t2] = $this->maquina(Cliente::create(['nome' => 'B', 'autorizado_em' => now(), 'ativo' => true]), 'b');
        $this->enviar(['detalhes' => [['id' => $d->id, 'dados' => ['cpu' => 99]]]], $t2)->assertOk();
        $this->assertEquals(17, $d->fresh()->dados['cpu']);
    }

    public function test_acao_exige_admin_permissao_e_e_entregue_uma_vez(): void
    {
        $d = $this->disp();
        $u = "/dispositivos/{$d->id}/acao";
        $this->como();
        $this->post($u, ['tipo' => 'mikrotik_reiniciar'])->assertForbidden();
        $d->update(['permite_acoes' => true]);
        $this->como('tecnico');
        $this->post($u, ['tipo' => 'mikrotik_reiniciar'])->assertForbidden();
        $this->como();
        $this->post($u, ['tipo' => 'shell'])->assertSessionHasErrors('tipo');
        $this->post($u, ['tipo' => 'mikrotik_desligar_interface', 'interface' => 'nao-existe'])->assertSessionHasErrors('interface');
        $this->post($u, ['tipo' => 'mikrotik_reiniciar'])->assertSessionHasNoErrors();
        $id = $this->enviar()->assertJsonPath('comandos.0.tipo', 'mikrotik_reiniciar')->json('comandos.0.id');
        $this->enviar()->assertJsonCount(0, 'comandos');
        [, $t2] = $this->maquina(Cliente::create(['nome' => 'B', 'autorizado_em' => now(), 'ativo' => true]), 'b');
        $this->withToken($t2)->postJson('/api/v1/resultado', ['id' => $id, 'ok' => true])->assertNotFound();
        $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $id, 'ok' => true, 'texto' => 'Concluído'])->assertOk();
        $this->assertSame('ok', Comando::find($id)->estado);
        $this->post($u, ['tipo' => 'mikrotik_reiniciar']);
        $this->travel(11)->minutes();
        $this->enviar()->assertJsonCount(0, 'comandos');
    }

    public function test_foto_da_camera_so_para_quem_opera_e_expira(): void
    {
        $d = $this->disp(['tipo' => 'cftv', 'integracao' => 'dahua']);
        $this->como('visualizador');
        $this->post("/dispositivos/{$d->id}/acao", ['tipo' => 'foto', 'canal' => 1])->assertForbidden();
        $this->como('tecnico');
        $this->post("/dispositivos/{$d->id}/acao", ['tipo' => 'foto', 'canal' => 2])->assertSessionHasNoErrors();
        $id = $this->enviar()->assertJsonPath('comandos.0.parametros.canal', '2')->json('comandos.0.id');
        $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $id, 'ok' => true, 'foto' => base64_encode("\xFF\xD8\xFFabc")])->assertOk();
        $this->get("/dispositivos/{$d->id}/foto")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/dispositivos/{$d->id}")->assertOk();
        $this->travel(61)->minutes();
        $this->artisan('sj:manutencao');
        $this->get("/dispositivos/{$d->id}/foto")->assertNotFound();
        Storage::disk('local')->assertMissing("fotos/{$d->id}.jpg");
    }

    public function test_forca_bruta_correlaciona_equipamentos_e_acesso_apos_falhas(): void
    {
        $d = $this->disp();
        $f = fn ($q, $x = []) => $x + ['tipo' => 'login_falha', 'usuario' => 'root', 'ip' => '203.0.113.9', 'quantidade' => $q];
        $this->enviar(['eventos' => [$f(9)]]);
        $this->assertSame(0, Incidente::count());
        $this->enviar(['eventos' => [$f(3)]]);
        $this->assertSame('alta', Incidente::sole()->severidade);
        $this->enviar(['eventos' => [$f(1, ['dispositivo' => $d->id])]]);
        $this->assertTrue(Incidente::where('severidade', 'critica')->where('titulo', 'like', 'Ataque de senha%2 equipamentos')->exists());
        $this->enviar(['eventos' => [['tipo' => 'login_ok', 'usuario' => 'root', 'ip' => '203.0.113.9', 'quantidade' => 1]]]);
        $this->assertTrue(Incidente::where('titulo', 'like', 'Acesso de 203.0.113.9 após%')->exists());
        $this->enviar(['eventos' => [['tipo' => 'inventado', 'quantidade' => 1]]])->assertUnprocessable();
        $this->como();
        $this->get('/seguranca')->assertOk()->assertSee('203.0.113.9');
        $this->get('/seguranca?ip=203.0.113.9&tipo=login_ok')->assertOk();
        $this->get('/incidentes')->assertOk();
        $this->get('/')->assertOk();
    }

    public function test_rede_aprende_e_depois_avisa_dispositivo_novo(): void
    {
        $v = fn ($m) => ['vizinhos' => [['ip' => '10.0.0.5', 'mac' => $m]]];
        $this->enviar($v('00:11:22:00:00:01'))->assertOk();
        $this->assertTrue(Vizinho::sole()->conhecido);
        $this->travel(3)->days();
        $this->enviar($v('00:11:22:00:00:02'));
        $this->enviar($v('da:11:22:00:00:03'));
        $this->assertSame(1, Incidente::where('categoria', 'seguranca')->count());
        $this->como('tecnico');
        $this->get('/seguranca')->assertOk()->assertSee('provável celular');
        $this->post('/vizinhos/'.Vizinho::where('mac', '00:11:22:00:00:02')->value('id').'/conhecer')->assertRedirect();
        $this->assertSame(0, Incidente::where('categoria', 'seguranca')->whereNull('resolvido_em')->count());
    }

    public function test_servico_vigiado_certificado_e_hd(): void
    {
        $this->como('tecnico');
        $this->put("/maquinas/{$this->m->uuid}", ['tipo' => 'servidor', 'servicos_vigiados' => "nginx\n\nmysql"])->assertSessionHasNoErrors();
        $this->enviar()->assertJsonPath('servicos', ['nginx', 'mysql']);
        $s = ['servicos' => [['nome' => 'nginx', 'ativo' => false], ['nome' => 'outro', 'ativo' => false]]];
        $this->enviar($s);
        $this->assertSame(0, Incidente::count());
        $this->enviar($s + ['temperatura' => 61.5, 'rustdesk_id' => '123456789', 'vms' => [['nome' => 'VM1', 'estado' => 'Running', 'cpu' => 3, 'memoria' => 2 ** 31]]]);
        $this->assertSame('Serviço parado: nginx', Incidente::sole()->titulo);
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertSee('VM1')->assertSee('61,5')->assertSee('123456789');
        $site = $this->disp(['tipo' => 'site', 'integracao' => 'site', 'ip' => 'exemplo.com.br']);
        $dvr = $this->disp(['tipo' => 'cftv', 'integracao' => 'dahua']);
        $this->enviar(['detalhes' => [['id' => $site->id, 'dados' => ['cert_dias' => 9]], ['id' => $dvr->id, 'dados' => ['hd_ok' => false]]]]);
        $this->assertTrue(Incidente::where('titulo', 'Certificado vence em 9 dia(s)')->exists());
        $this->assertTrue(Incidente::where('titulo', 'HD do gravador com problema')->exists());
        $this->enviar(['detalhes' => [['id' => $site->id, 'dados' => ['cert_dias' => 80]]]]);
        $this->assertNotNull(Incidente::where('tipo', 'cert')->sole()->resolvido_em);
    }

    public function test_aviso_whatsapp_abre_agrupa_e_avisa_normalizacao(): void
    {
        $this->como();
        $this->post('/configuracoes', ['grupo' => 'whatsapp', 'wa_ativo' => '1', 'wa_url' => 'https://evo.exemplo.com', 'wa_instancia' => 'loja', 'wa_chave' => 'chave-secreta', 'wa_versao' => '2', 'wa_destinos' => '5541999990000, 123@g.us', 'wa_severidade' => 'alta'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('chave-secreta', DB::table('ajustes')->where('chave', 'wa_chave')->value('valor'));
        $this->get('/configuracoes')->assertOk()->assertDontSee('chave-secreta');
        Http::fake(['evo.exemplo.com/*' => Http::response(['ok' => 1], 201)]);
        $this->enviar(['seguranca' => ['antivirus' => false, 'firewall' => null]]);
        $this->assertSame(2, Aviso::count());
        $this->artisan('sj:avisar');
        Http::assertSent(fn ($r) => $r->url() === 'https://evo.exemplo.com/message/sendText/loja' && $r->hasHeader('apikey', 'chave-secreta') && $r['number'] === '5541999990000' && str_contains($r['text'], 'Antivírus desligado') && str_contains($r['text'], 'Cliente A'));
        $this->enviar(['seguranca' => ['antivirus' => true]]);
        $this->assertSame(4, Aviso::count());
        $this->artisan('sj:avisar');
        $this->assertSame(0, Aviso::where('estado', 'pendente')->count());
        // Severidade média não avisa.
        $this->post('/incidentes', ['cliente_id' => $this->c->id, 'titulo' => 'Impressora', 'severidade' => 'media']);
        $this->assertSame(4, Aviso::count());
        $n = count(Http::recorded());
        foreach (range(1, 5) as $i) {
            Aviso::create(['canal' => 'wa', 'destino' => '5541999990000', 'texto' => "a$i"]);
        }
        $this->artisan('sj:avisar');
        $this->assertCount($n + 1, Http::recorded());
    }

    public function test_aviso_que_falha_insiste_por_um_dia(): void
    {
        Ajuste::gravar(['wa_url' => 'https://evo.exemplo.com', 'wa_instancia' => 'x']);
        Http::fake(['*' => Http::response('erro', 500)]);
        Aviso::create(['canal' => 'wa', 'destino' => '55', 'texto' => 'a']);
        foreach (range(1, 6) as $_) {
            $this->artisan('sj:avisar');
        }
        // Não desiste em poucos minutos: espaça as tentativas e só para depois de um dia.
        $this->assertSame(['pendente', 1], [Aviso::sole()->estado, Aviso::sole()->tentativas]);
        $this->travel(25)->hours();
        $this->artisan('sj:avisar');
        $this->assertSame(['falhou', 2], [Aviso::sole()->estado, Aviso::sole()->tentativas]);
    }

    public function test_chamado_com_tempo_anexo_e_prazo(): void
    {
        $tec = $this->como('tecnico');
        $this->get('/incidentes/novo')->assertOk();
        $this->post('/incidentes', ['cliente_id' => $this->c->id, 'titulo' => 'Sem e-mail', 'severidade' => 'alta'])->assertSessionHasNoErrors();
        $i = Incidente::sole();
        $this->assertEqualsWithDelta(8, now()->diffInHours($i->prazo_em), 0.1);
        $this->post("/incidentes/{$i->id}/itens", ['texto' => 'Vi <script>', 'minutos' => 30, 'modalidade' => 'remoto', 'arquivo' => UploadedFile::fake()->create('foto.pdf', 50, 'application/pdf')])->assertSessionHasNoErrors();
        $this->post("/incidentes/{$i->id}/itens", ['arquivo' => UploadedFile::fake()->create('a.php', 5, 'application/x-php')])->assertSessionHasErrors('arquivo');
        $this->get("/incidentes/{$i->id}")->assertOk()->assertSee('foto.pdf')->assertSee('30 min remoto')->assertDontSee('Vi <script>', false);
        $this->get('/anexos/'.$i->itens()->first()->id)->assertOk()->assertDownload('foto.pdf');
        $this->put("/incidentes/{$i->id}", ['severidade' => 'critica', 'assumido_por' => $tec->id])->assertSessionHasNoErrors();
        $this->travel(5)->hours();
        $this->assertTrue($i->fresh()->atrasado());
        $this->post("/incidentes/{$i->id}/resolver", ['nota' => 'Feito'])->assertSessionHasNoErrors();
        $this->get('/incidentes?ver=todos&categoria=chamado')->assertOk()->assertSee('Sem e-mail');
        $this->como('visualizador');
        $this->post("/incidentes/{$i->id}/itens", ['texto' => 'x'])->assertForbidden();
    }

    public function test_acesso_remoto_senha_unica_lanca_horas_e_troca_no_fim(): void
    {
        $this->m->update(['rustdesk_id' => '123456789', 'visto_em' => now()]);
        $this->como('tecnico');
        $this->post("/maquinas/{$this->m->uuid}/acessar")->assertRedirect();
        $a = Acesso::sole();
        $senha = $a->comando->parametros['senha'];
        $this->get("/acessos/{$a->id}")->assertOk()->assertDontSee($senha);
        $id = $this->enviar()->assertJsonPath('comandos.0.parametros.senha', $senha)->json('comandos.0.id');
        $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $id, 'ok' => true])->assertOk();
        $this->get("/acessos/{$a->id}")->assertOk()->assertSee($senha)->assertSee('rustdesk://connection/new/123456789', false);
        $this->como();
        $this->get("/acessos/{$a->id}")->assertForbidden();
        $this->post("/maquinas/{$this->m->uuid}/acessar")->assertSessionHasErrors('acesso');
        $this->como('tecnico');
        $i = Incidente::create(['cliente_id' => $this->c->id, 'tipo' => 'chamado', 'severidade' => 'media', 'titulo' => 'X', 'aberto_em' => now()]);
        $this->post("/acessos/{$a->id}/encerrar", ['minutos' => 45, 'incidente_id' => $i->id])->assertSessionHasNoErrors();
        $this->assertSame(45, $i->itens()->sole()->minutos);
        $this->assertNull($a->comando->fresh()->parametros);
        $this->assertNotSame($senha, $this->enviar()->json('comandos.0.parametros.senha'));
    }

    public function test_senha_fixa_por_maquina(): void
    {
        $this->m->update(['rustdesk_id' => '123456789', 'visto_em' => now()]);
        $url = "/maquinas/{$this->m->uuid}";
        $responder = function (bool $ok, string $texto = 'Concluído') {
            $c = $this->enviar()->assertJsonPath('comandos.0.tipo', 'rustdesk_senha')->json('comandos.0');
            $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $c['id'], 'ok' => $ok, 'texto' => $texto])->assertOk();

            return $c['parametros']['senha'];
        };

        // Técnico não liga; administrador liga.
        $this->como('tecnico');
        $this->post("$url/senha-remota", ['acao' => 'definir'])->assertForbidden();
        $this->post("$url/senha-remota/ver")->assertNotFound();
        $this->como();
        $this->post("$url/senha-remota", ['acao' => 'desligar'])->assertSessionHasErrors('acesso');
        $this->post("$url/senha-remota", ['acao' => 'definir'])->assertSessionHasNoErrors();
        $this->assertNull($this->m->fresh()->senha_fixa);
        $this->get($url)->assertSee('Trocando a senha');
        $this->post("$url/senha-remota", ['acao' => 'definir'])->assertSessionHasErrors('acesso');
        $this->post("$url/acessar")->assertSessionHasErrors('acesso');
        $senha = $responder(true);
        $this->assertSame(24, strlen($senha));
        $this->assertSame($senha, $this->m->fresh()->senha_fixa);
        $this->assertStringNotContainsString($senha, DB::table('maquinas')->where('id', $this->m->id)->value('senha_fixa'));
        $this->assertArrayNotHasKey('senha_fixa', $this->m->fresh()->toArray());
        $this->assertNull(Comando::where('tipo', 'rustdesk_fixa')->sole()->parametros);

        // A página da máquina não mostra a senha; o clique mostra e registra.
        $this->como('tecnico');
        $this->get($url)->assertOk()->assertSee('Ver senha fixa')->assertDontSee($senha)->assertDontSee('Ligar senha fixa');
        $this->post("$url/senha-remota/ver")->assertOk()->assertSee($senha)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseHas('auditoria', ['acao' => 'Senha fixa vista']);
        $this->como('visualizador');
        $this->post("$url/senha-remota/ver")->assertForbidden();

        // Acesso na hora, e encerrar não troca a senha.
        $this->como('tecnico');
        $this->post("$url/acessar")->assertRedirect();
        $a = Acesso::sole();
        $this->get("/acessos/{$a->id}")->assertSee($senha)->assertSee('Senha desta máquina');
        $this->como();
        $this->post("$url/senha-remota", ['acao' => 'definir'])->assertSessionHasErrors('acesso');
        $this->como('tecnico');
        $this->post("/acessos/{$a->id}/encerrar", ['minutos' => 5])->assertSessionHasNoErrors();
        $this->assertSame([], $this->enviar()->json('comandos'));
        // Alguém gerou a temporária no computador: o próximo acesso manda a fixa de novo, e só nesse.
        $this->enviar(['eventos' => [['tipo' => 'acesso_local', 'detalhe' => 'Senha temporária gerada no próprio computador', 'quantidade' => 1]]])->assertOk();
        $this->assertSame(0, Incidente::where('categoria', 'seguranca')->count());
        $this->post("$url/acessar")->assertRedirect();
        $a = Acesso::latest('id')->first();
        $this->assertSame('pendente', $a->comando->estado ?? 'pendente');
        $this->assertSame($senha, $responder(true));
        $this->get("/acessos/{$a->id}")->assertSee($senha);
        $this->post("/acessos/{$a->id}/encerrar", ['minutos' => 5])->assertSessionHasNoErrors();

        // Troca recusada pela máquina mantém a atual; depois troca e desliga.
        $this->como();
        $this->post("$url/senha-remota", ['acao' => 'definir']);
        $responder(false, 'Settings are disabled!');
        $this->assertSame($senha, $this->m->fresh()->senha_fixa);
        $this->get($url)->assertSee('Settings are disabled!');
        $this->post("$url/senha-remota", ['acao' => 'definir']);
        $nova = $responder(true);
        $this->assertNotSame($senha, $nova);
        $this->assertSame($nova, $this->m->fresh()->senha_fixa);
        $this->get($url)->assertDontSee('falhou');
        $this->post("$url/senha-remota", ['acao' => 'desligar'])->assertSessionHasNoErrors();
        $this->assertNotSame($nova, $responder(true));
        $this->assertNull($this->m->fresh()->senha_fixa);
        foreach (DB::table('auditoria')->get() as $l) {
            $this->assertStringNotContainsString($nova, json_encode($l));
        }
    }

    public function test_trafego_da_maquina_e_opcional(): void
    {
        $this->enviar()->assertOk();
        $this->assertNull($this->m->metricas()->latest('id')->first()->rx);
        $this->enviar(['trafego' => ['rx_bps' => 5e6, 'tx_bps' => 1e6]])->assertOk();
        $this->assertEquals([5e6, 1e6], [$this->m->metricas()->latest('id')->first()->rx, $this->m->fresh()->atual['tx']]);
        $this->enviar(['trafego' => ['rx_bps' => -1, 'tx_bps' => 1]])->assertStatus(422);
    }

    public function test_contrato_franquia_e_mensalidade(): void
    {
        $this->como();
        $this->get('/contratos')->assertOk();
        $this->post('/planos', ['nome' => 'Básico', 'valor' => 300, 'horas_remoto' => 1, 'visitas' => 1])->assertSessionHasNoErrors();
        $this->get('/contratos/novo')->assertOk();
        $d = ['valor' => 300, 'horas_remoto' => 1, 'visitas' => 1, 'inicio' => now()->subMonth()->toDateString(), 'dia_vencimento' => 10];
        $this->post('/contratos', $d + ['cliente_id' => $this->c->id, 'plano_id' => 1])->assertSessionHasNoErrors();
        $c = Contrato::sole();
        $i = Incidente::create(['cliente_id' => $this->c->id, 'tipo' => 'chamado', 'severidade' => 'media', 'titulo' => 'X', 'aberto_em' => now()]);
        foreach ([['remoto', 80], ['externo', 60], ['externo', 30]] as [$m, $min]) {
            $i->itens()->create(['texto' => 'x', 'minutos' => $min, 'modalidade' => $m]);
        }
        $this->assertSame(['remoto' => 80, 'visitas' => 1, 'excede_min' => 20, 'excede_visitas' => 0], $c->uso(now()));
        $this->assertSame(0, $c->uso(now()->subMonthNoOverflow())['remoto']);
        $this->artisan('sj:mensalidades');
        $this->assertSame(0, Mensalidade::count());
        $this->put("/contratos/{$c->id}", $d + ['gerar_mensalidade' => 1, 'ativo' => 1])->assertSessionHasNoErrors();
        $this->artisan('sj:mensalidades');
        $this->artisan('sj:mensalidades');
        $this->assertSame(1, Mensalidade::count());
        $this->get('/contratos')->assertOk()->assertSee('Excedeu 20 min');
        $this->post('/mensalidades/'.Mensalidade::sole()->id.'/pagar')->assertRedirect();
        $this->get("/contratos/{$c->id}/editar")->assertOk();
        $this->get("/clientes/{$this->c->id}")->assertOk()->assertSee('1 h 20 min de 1 h');
        $this->como('tecnico');
        $this->get('/contratos')->assertForbidden();
        $this->get('/configuracoes')->assertForbidden();
    }

    public function test_relatorio_e_planilha_segura(): void
    {
        $d = $this->disp();
        foreach ([true, false, false, false, false] as $ok) {
            $this->enviar(['verificacoes' => [['id' => $d->id, 'ok' => $ok]]]);
        }
        Incidente::create(['cliente_id' => $this->c->id, 'tipo' => 'chamado', 'severidade' => 'media', 'titulo' => '=HYPERLINK("x")', 'aberto_em' => now()]);
        $q = '?cliente='.$this->c->id.'&inicio='.now()->subDays(2)->toDateString().'&fim='.now()->toDateString();
        $this->como('visualizador');
        $this->get('/relatorios')->assertOk();
        $this->get('/relatorios/ver'.$q)->assertOk()->assertSee('20,00%')->assertSee('MikroTik sem resposta');
        $this->get('/relatorios/csv'.$q)->assertOk()->assertSee("'=HYPERLINK", false);
        $this->get('/relatorios/ver?cliente='.$this->c->id.'&inicio=2026-02-01&fim=2026-01-01')->assertSessionHasErrors('fim');
    }

    public function test_ia_nao_recebe_nome_do_cliente(): void
    {
        $this->como('tecnico');
        $this->get('/ia')->assertOk()->assertSee('desligada');
        $this->enviar(['seguranca' => ['antivirus' => false]]);
        $i = Incidente::sole();
        $this->post("/incidentes/{$i->id}/ia")->assertNotFound();
        Ajuste::gravar(['ia_ativo' => '1', 'ia_chave' => 'k']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Causa provável']]])]);
        $this->post("/incidentes/{$i->id}/ia")->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', 'k') && $r['model'] === 'claude-haiku-5-5' && ! str_contains($r->body(), 'Cliente A'));
        $this->get("/incidentes/{$i->id}")->assertOk()->assertSee('Causa provável');
        $this->post('/ia')->assertSessionHasNoErrors();
        $this->get('/ia')->assertOk()->assertSee('Causa provável');
    }

    public function test_conectores_zabbix_e_wazuh(): void
    {
        $this->m->update(['nome' => 'SRV-WEB']);
        Ajuste::gravar(['zbx_ativo' => '1', 'zbx_url' => 'https://zbx', 'zbx_token' => 't', 'wzh_ativo' => '1', 'wzh_url' => 'https://wzh:9200', 'wzh_usuario' => 'u', 'wzh_senha' => 's']);
        $lista = [['triggerid' => '7', 'description' => 'Link lento', 'priority' => '4', 'hosts' => [['name' => 'srv-web']]], ['triggerid' => '8', 'description' => 'X', 'priority' => '3', 'hosts' => [['name' => 'desconhecido']]]];
        $w = [['_source' => ['timestamp' => '2026-12-30T12:00:00.000-0300', 'agent' => ['name' => 'SRV-WEB'], 'rule' => ['id' => '5712', 'level' => 13, 'description' => 'Brute force'], 'data' => ['srcip' => '203.0.113.5']]]];
        Http::fake(['zbx/*' => Http::sequence()->push(['result' => $lista])->push(['result' => []]), 'wzh*' => Http::sequence()->push(['hits' => ['hits' => $w]])->push(['hits' => ['hits' => []]])]);
        $this->artisan('sj:conectores');
        $this->assertSame($this->m->id, Incidente::where('chave_aberta', 'zbx:7')->value('maquina_id'));
        $this->assertSame('Wazuh: Brute force', Incidente::where('categoria', 'seguranca')->value('titulo'));
        $this->assertSame('203.0.113.5', Evento::sole()->ip);
        $this->como();
        $this->get('/incidentes')->assertOk()->assertSee('Sem cliente');
        $this->get('/incidentes/'.Incidente::where('chave_aberta', 'zbx:8')->value('id'))->assertOk();
        $this->get('/')->assertOk();
        $this->artisan('sj:conectores');
        $this->assertSame(0, Incidente::where('chave_aberta', 'like', 'zbx:%')->count());
    }

    public function test_configuracoes_gravam_todos_os_grupos(): void
    {
        $this->como();
        foreach ([['grupo' => 'email', 'mail_porta' => 587, 'mail_severidade' => 'media', 'mail_host' => 'smtp.x.com', 'mail_de' => 'a@x.com', 'mail_destinos' => 'b@x.com', 'mail_ativo' => 1], ['grupo' => 'sla', 'sla_critica' => 2, 'sla_alta' => 4, 'sla_media' => 9, 'sla_baixa' => 48], ['grupo' => 'rustdesk', 'rd_host' => 'rd.x.com', 'rd_key' => 'abc+/='], ['grupo' => 'ia', 'ia_modelo' => 'claude-haiku-5-5', 'ia_limite' => 5], ['grupo' => 'conectores', 'conectores_tls' => 1]] as $g) {
            $this->post('/configuracoes', $g)->assertSessionHasNoErrors();
        }
        $this->enviar()->assertJsonPath('rustdesk.host', 'rd.x.com');
        $this->post('/configuracoes', ['grupo' => 'whatsapp', 'wa_url' => 'file:///etc/passwd', 'wa_versao' => '2', 'wa_severidade' => 'alta'])->assertSessionHasErrors('wa_url');
        $this->post('/configuracoes/testar', ['o_que' => 'mail'])->assertSessionHas('ok');
    }
}

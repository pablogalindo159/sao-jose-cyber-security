<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Comando;
use App\Models\Contrato;
use App\Models\Copia;
use App\Models\Dispositivo;
use App\Models\EnvioExterno;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Plantao;
use App\Models\Rack;
use App\Models\RackItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ComplementosTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    private Maquina $m;

    private string $t;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true, 'codigo_externo' => '10']);
        $x = CodigoAtivacao::gerarTexto();
        CodigoAtivacao::create(['cliente_id' => $this->c->id, 'hash' => CodigoAtivacao::hashDe($x), 'final' => 'AAAA', 'limite_usos' => 1, 'expira_em' => now()->addDay()]);
        $r = $this->postJson('/api/v1/ativar', ['codigo' => $x, 'identificador' => str_repeat('a', 64), 'nome' => 'SRV', 'sistema' => 'windows', 'tipo' => 'servidor', 'versao_app' => '1.1.0']);
        $this->m = Maquina::sole();
        $this->t = $r->json('token');
    }

    private function enviar(array $extra = [])
    {
        $this->app['cache']->flush();

        return $this->withToken($this->t)->postJson('https://localhost/api/v1/status', $extra + ['versao_app' => '1.1.0', 'nome' => 'SRV', 'cpu' => 10, 'memoria' => 40, 'ligada_ha' => 100, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 50]]])->assertOk();
    }

    private function resultado(int $id, array $x)
    {
        return $this->withToken($this->t)->postJson('/api/v1/resultado', $x + ['id' => $id, 'ok' => true]);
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
        return Dispositivo::create($x + ['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'integracao' => 'routeros', 'permite_acoes' => true]);
    }

    public function test_backup_guarda_cifrado_compara_e_avisa_mudanca(): void
    {
        $d = $this->disp(['fazer_backup' => true]);
        $manda = function (string $conf) use ($d) {
            $this->artisan('sj:copias');
            $id = $this->enviar()->json('comandos.0.id');
            $this->resultado($id, ['arquivo' => base64_encode($conf), 'cert' => str_repeat('c', 64)])->assertOk();

            return $d->refresh();
        };
        $a = str_repeat("/ip address add\n", 6);
        $manda($a.'add segredo=abc');
        $this->assertSame(str_repeat('c', 64), $d->fresh()->ssh_fixado);
        $this->assertStringNotContainsString('segredo=abc', DB::table('copias')->value('conteudo'));
        $manda($a.'add segredo=abc');
        $this->assertSame(1, Copia::count());
        $this->assertSame(0, Incidente::where('categoria', '!=', 'vulnerabilidade')->count());
        $manda($a.'add segredo=xyz<b>');
        $this->assertSame(2, Copia::count());
        $this->assertSame('config_alterada', Evento::sole()->tipo);
        $this->assertStringStartsWith('Configuração alterada', Incidente::where('categoria', '!=', 'vulnerabilidade')->sole()->titulo);
        $this->como();
        $this->get('/copias/'.Copia::latest('id')->value('id'))->assertOk()->assertSee('segredo=abc')->assertSee('segredo=xyz')->assertDontSee('xyz<b>', false);
        $this->get('/copias/'.Copia::latest('id')->value('id').'/baixar')->assertOk()->assertDownload();
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertSee('2 versões guardadas');
        $this->como('tecnico');
        $this->get('/copias/1')->assertForbidden();
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertDontSee('versões guardadas');
    }

    public function test_peer_novo_nao_grava_chave_privada(): void
    {
        $d = $this->disp(['dados' => ['tuneis' => [['nome' => 'wg1', 'chave' => 'CHAVEPUBLICA=', 'porta' => 13231]], 'peers' => [['nome' => 'Velho', 'chave' => 'K=', 'handshake_ha' => 5]]], 'dados_em' => now()]);
        $x = ['interface' => 'wg1', 'nome' => 'Note', 'endereco' => '10.9.0.5', 'servidor' => 'vpn.x.com', 'redes' => '10.9.0.0/24, 192.168.0.0/24'];
        $this->como('tecnico');
        $this->post("/dispositivos/{$d->id}/peers", $x)->assertForbidden();
        $this->como();
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertSee('Criar peer WireGuard');
        $r = $this->post("/dispositivos/{$d->id}/peers", $x)->assertOk()->assertSee('Endpoint = vpn.x.com:13231')->assertSee('AllowedIPs = 10.9.0.0/24,192.168.0.0/24');
        preg_match('/PrivateKey = (\S{44})/', html_entity_decode($r->getContent()), $k);
        $p = Comando::sole()->parametros;
        $this->assertSame(base64_encode(sodium_crypto_scalarmult_base(base64_decode($k[1]))), $p['chave']);
        $this->assertStringNotContainsString($k[1], json_encode([$p, DB::table('auditoria')->pluck('detalhes')]));
        $this->post("/dispositivos/{$d->id}/peers", ['redes' => "0.0.0.0/0\nPostUp = x"] + $x)->assertSessionHasErrors('redes');
        $this->post("/dispositivos/{$d->id}/acao", ['tipo' => 'mikrotik_remover_peer', 'chave' => 'outra'])->assertSessionHasErrors('interface');
        $this->post("/dispositivos/{$d->id}/acao", ['tipo' => 'mikrotik_remover_peer', 'chave' => 'K='])->assertSessionHasNoErrors();
        $this->post("/dispositivos/{$d->id}/acao", ['tipo' => 'opnsense_reiniciar'])->assertForbidden();
    }

    public function test_vigia_peer_canal_vm_temperatura_e_perda(): void
    {
        $d = $this->disp(['vigiados' => ['Loja 2']]);
        $dvr = $this->disp(['nome' => 'DVR', 'tipo' => 'cftv', 'integracao' => 'dahua']);
        $this->m->update(['vms_vigiadas' => ['VM1']]);
        $ruim = ['temperatura' => 90, 'vms' => [['nome' => 'VM1', 'estado' => 'Off', 'cpu' => 0, 'memoria' => 0], ['nome' => 'VM2', 'estado' => 'Off', 'cpu' => 0, 'memoria' => 0]],
            'verificacoes' => [['id' => $d->id, 'ok' => true, 'ms' => 30, 'perda' => 50]],
            'detalhes' => [['id' => $d->id, 'dados' => ['peers' => [['nome' => 'Loja 2', 'handshake_ha' => 900], ['nome' => 'Outro', 'handshake_ha' => null]]]], ['id' => $dvr->id, 'dados' => ['canais' => [['numero' => 1, 'ok' => true, 'gravando' => false], ['numero' => 3, 'ok' => false]]]]]];
        foreach (range(1, 5) as $_) {
            $this->enviar($ruim);
        }
        $tit = Incidente::pluck('titulo')->sort()->values()->all();
        $this->assertSame(['Canal 1 sem gravação nas últimas 2 horas', 'Câmera do canal 3 sem vídeo', 'Máquina virtual desligada: VM1', 'Perda de pacotes em 50%', 'Temperatura em 90 °C', 'VPN desconectada: Loja 2'], collect($tit)->sortBy(fn ($x) => iconv('UTF-8', 'ASCII//TRANSLIT', $x))->sort()->values()->all());
        $bom = $ruim;
        $bom['temperatura'] = 50;
        $bom['vms'][0]['estado'] = 'Running';
        $bom['verificacoes'][0]['perda'] = 0;
        $bom['detalhes'][0]['dados']['peers'][0]['handshake_ha'] = 20;
        $bom['detalhes'][1]['dados']['canais'] = [['numero' => 1, 'ok' => true, 'gravando' => true], ['numero' => 3, 'ok' => true]];
        $this->enviar($bom);
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->count());
        $this->como();
        $this->get("/dispositivos/{$dvr->id}")->assertOk()->assertSee('Gravando');
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertSee('Latência');
        // Deixar de vigiar fecha o que estava aberto.
        $this->enviar($ruim);
        $this->enviar($ruim);
        $this->put("/maquinas/{$this->m->uuid}", ['tipo' => 'servidor'])->assertSessionHasNoErrors();
        $this->assertSame(0, Incidente::where('titulo', 'like', 'Máquina virtual%')->whereNull('resolvido_em')->count());
    }

    public function test_inventario_compara_e_mostra_atualizacoes(): void
    {
        $inv = fn ($p, $gb, $x = []) => $this->withToken($this->t)->postJson('/api/v1/inventario', $x + ['memoria_total' => $gb * 2 ** 30, 'programas' => array_map(fn ($n) => ['nome' => $n, 'versao' => '1'], $p)])->assertOk();
        $inv(['A', 'B'], 16, ['atualizacoes' => ['pendentes' => 7, 'seguranca' => 2, 'reiniciar' => true]]);
        $this->assertSame('baixa', Incidente::sole()->severidade);
        $inv([], 16);
        $this->assertSame(0, Evento::count());
        $inv(['A', 'B'], 16);
        $inv(['A', 'C'], 8);
        $this->assertSame(['hardware', 'programa_novo', 'programa_removido'], Evento::pluck('tipo')->sort()->values()->all());
        $this->assertTrue(Incidente::where('titulo', 'Memória diminuiu de 16 GB para 8 GB')->exists());
        $this->como();
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertSee('7 pendentes, 2 de segurança')->assertSee('Precisa reiniciar');
    }

    public function test_reiniciar_servico_so_da_lista_e_por_admin(): void
    {
        $this->m->update(['servicos_vigiados' => ['Spooler'], 'servicos' => [['nome' => 'Spooler', 'ativo' => true]]]);
        $u = "/maquinas/{$this->m->uuid}/servico";
        $this->como('tecnico');
        $this->post($u, ['servico' => 'Spooler'])->assertForbidden();
        $this->como();
        $this->post($u, ['servico' => 'WinDefend'])->assertSessionHasErrors('servico');
        $this->post($u, ['servico' => 'Spooler'])->assertSessionHasNoErrors();
        $this->enviar()->assertJsonPath('comandos.0.tipo', 'servico_reiniciar');
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertSee('aguardando');
    }

    public function test_plantao_recebe_e_escalonamento_chama_uma_vez(): void
    {
        $u = $this->como();
        Ajuste::gravar(['wa_ativo' => '1', 'wa_url' => 'https://evo', 'wa_instancia' => 'x', 'wa_severidade' => 'alta']);
        $this->post('/configuracoes', ['grupo' => 'plantao', 'esc_minutos' => 10, 'esc_destinos' => '5541900000009'])->assertSessionHasNoErrors();
        $this->put("/equipe/{$u->id}", ['papel' => 'admin', 'whatsapp' => '5541900000001'])->assertSessionHasNoErrors();
        $this->put("/equipe/{$u->id}", ['papel' => 'visualizador'])->assertSessionHasErrors('papel');
        $this->post('/plantoes', ['user_id' => $u->id, 'inicio' => now()->subHour()->format('Y-m-d\TH:i'), 'fim' => now()->addHour()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->get('/equipe')->assertOk()->assertSee('Agora');
        $this->enviar(['seguranca' => ['antivirus' => false]]);
        $this->assertSame('5541900000001', Aviso::sole()->destino);
        Http::fake(['evo/*' => Http::response([], 201)]);
        $this->artisan('sj:avisar');
        $this->assertSame(1, Aviso::count());
        $this->travel(11)->minutes();
        $this->artisan('sj:avisar');
        $this->artisan('sj:avisar');
        $this->assertSame(1, Aviso::where('destino', '5541900000009')->count());
        $this->delete('/plantoes/'.Plantao::value('id'))->assertRedirect();
    }

    public function test_api_do_infosjp(): void
    {
        $this->como();
        $r = $this->post('/configuracoes', ['grupo' => 'integracao', 'int_ativo' => 1, 'int_url' => 'https://sistema.exemplo.com/webhook'])->assertSessionHas('chaves');
        [$tok, $seg] = session('chaves');
        $this->assertNotSame($tok, Ajuste::ler('int_token'));
        $this->get('/configuracoes')->assertOk()->assertSee($tok);
        $this->flushSession();
        $api = fn ($m, $u, $d = [], $k = null) => $this->withToken($k ?? $tok)->json($m, "/api/v1/integracao/$u", $d);
        $api('GET', 'incidentes', [], 'errado')->assertUnauthorized();
        $api('GET', 'incidentes', [], $this->t)->assertUnauthorized();
        $api('PUT', 'clientes/55', ['nome' => 'Novo'])->assertCreated();
        $api('PUT', 'clientes/55', ['nome' => 'Novo Nome', 'autorizado_em' => '2026-01-01'])->assertOk();
        $this->assertNull(Cliente::where('codigo_externo', '55')->sole()->autorizado_em);
        $n = $api('POST', 'incidentes', ['cliente_codigo' => '10', 'titulo' => 'Sem rede', 'os' => '4413'])->assertCreated()->json('id');
        $this->assertSame($n, $api('POST', 'incidentes', ['cliente_codigo' => '10', 'titulo' => 'Sem rede', 'os' => '4413'])->assertOk()->json('id'));
        Contrato::create(['cliente_id' => $this->c->id, 'valor' => 1, 'horas_remoto' => 1, 'visitas' => 0, 'inicio' => now()]);
        Incidente::find($n)->itens()->create(['minutos' => 90, 'modalidade' => 'remoto']);
        $api('GET', 'clientes/10/uso?mes='.now()->format('Y-m'))->assertOk()->assertJson(['usado_minutos' => 90, 'excedente_minutos' => 30, 'tem_contrato' => true]);
        $api('GET', 'clientes/999/uso?mes=2026-01')->assertNotFound();
        $api('GET', 'incidentes?codigo=10')->assertOk()->assertJsonPath('data.0.minutos_remoto', 90);
        $api('PUT', "incidentes/$n/os", ['os' => '5000'])->assertJsonPath('os', '5000');
        Http::fake(['sistema.exemplo.com/*' => Http::response('ok')]);
        $this->assertSame(1, EnvioExterno::count());
        $this->artisan('sj:avisar');
        Http::assertSent(fn ($r) => $r->header('X-SJ-Assinatura')[0] === hash_hmac('sha256', $r->header('X-SJ-Data')[0].'.'.$r->body(), $seg) && $r['evento'] === 'incidente.aberto' && $r['dados']['cliente_codigo'] === '10');
        Ajuste::gravar(['int_ativo' => '0']);
        $api('GET', 'incidentes')->assertUnauthorized();
    }

    public function test_racks_portas_qr_e_etiqueta(): void
    {
        $this->como('tecnico');
        $this->post('/racks', ['cliente_id' => $this->c->id, 'nome' => 'Rack 1', 'altura' => 12])->assertRedirect('/racks/'.($k = Rack::value('id')));
        $x = ['nome' => 'Switch', 'tipo' => 'switch', 'posicao' => 5, 'altura' => 2, 'portas' => 24, 'etiqueta' => 'EQ-77'];
        $this->post("/racks/$k/itens", $x)->assertSessionHasNoErrors();
        $this->post("/racks/$k/itens", ['posicao' => 6, 'altura' => 1] + $x)->assertSessionHasErrors('posicao');
        $this->post("/racks/$k/itens", ['posicao' => 12] + $x)->assertSessionHasErrors('posicao');
        $i = RackItem::sole();
        $this->put("/racks/$k/itens/{$i->id}", ['nome' => 'Switch A'] + $x)->assertSessionHasNoErrors();
        $this->post("/rack-itens/{$i->id}/portas", ['numero' => 25, 'situacao' => 'uso'])->assertSessionHasErrors('numero');
        $this->post("/rack-itens/{$i->id}/portas", ['numero' => 3, 'situacao' => 'uso', 'destino' => 'Caixa 2', 'etiqueta' => 'PC-9'])->assertSessionHasNoErrors();
        foreach (["/racks/$k", '/racks', "/racks/$k/etiquetas", "/q/{$i->codigo}", "/q/{$i->codigo}?porta=3"] as $u) {
            $this->get($u)->assertOk();
        }
        $this->get("/racks/$k")->assertSee('Caixa 2');
        $this->get('/etiqueta?c=EQ-77')->assertRedirect("/q/{$i->codigo}");
        $this->get('/etiqueta?c=PC-9')->assertRedirect("/q/{$i->codigo}?porta=3");
        $this->get('/etiqueta?c=nada')->assertSessionHasErrors('etiqueta');
        $this->delete("/racks/$k")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get("/q/{$i->codigo}")->assertRedirect('/entrar');
    }

    public function test_relatorio_mensal_vai_em_pdf_e_reajuste(): void
    {
        $this->como();
        $this->put("/clientes/{$this->c->id}", ['nome' => 'Cliente A', 'relatorio_email' => 'dono@x.com', 'codigo_externo' => '10', 'autorizado_em' => '2026-01-01', 'ativo' => 1])->assertSessionHasNoErrors();
        Ajuste::gravar(['mail_ativo' => '1', 'mail_de' => 'a@x.com', 'mail_host' => 'x']);
        $this->artisan('sj:relatorios');
        $m = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $m);
        $anexo = $m[0]->getOriginalMessage()->getAttachments()[0];
        $this->assertStringStartsWith('%PDF', $anexo->getBody());
        $q = '?cliente='.$this->c->id.'&inicio='.now()->subDay()->toDateString().'&fim='.now()->toDateString();
        $this->get('/relatorios/pdf'.$q)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $k = Contrato::create(['cliente_id' => $this->c->id, 'valor' => 200, 'horas_remoto' => 1, 'visitas' => 0, 'inicio' => now(), 'proximo_reajuste' => now()->addDays(5)]);
        $this->get('/contratos')->assertOk()->assertSee('Reajuste');
        $this->post("/contratos/{$k->id}/reajustar", ['percentual' => 5.5])->assertSessionHasNoErrors();
        $this->assertEquals(211, $k->fresh()->valor);
    }

    public function test_ia_automatica_respeita_limite(): void
    {
        Ajuste::gravar(['ia_ativo' => '1', 'ia_auto' => '1', 'ia_chave' => 'k', 'ia_limite' => '1']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Ok']]])]);
        foreach (['a', 'b'] as $t) {
            Incidente::create(['cliente_id' => $this->c->id, 'tipo' => 'x', 'severidade' => 'critica', 'titulo' => $t, 'aberto_em' => now()->subMinutes(5)]);
        }
        $this->artisan('sj:ia');
        $this->artisan('sj:ia');
        Http::assertSentCount(1);
    }

    public function test_varredura_so_alerta_se_vier_de_dentro(): void
    {
        $d = $this->disp(['tipo' => 'opnsense', 'integracao' => 'opnsense']);
        $e = fn ($ip) => ['eventos' => [['tipo' => 'varredura', 'ip' => $ip, 'detalhe' => '20 portas', 'quantidade' => 30, 'dispositivo' => $d->id]]];
        $this->enviar($e('203.0.113.8'));
        $this->assertSame(0, Incidente::count());
        $this->enviar($e('192.168.0.50'));
        $this->assertSame('alta', Incidente::sole()->severidade);
        $this->como();
        $this->get('/?tv=1')->assertOk()->assertSee('Sair do modo TV');
    }
}

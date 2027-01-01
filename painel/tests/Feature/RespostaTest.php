<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\AnaliseConfig;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Comando;
use App\Models\Copia;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Protecao;
use App\Models\User;
use App\Services\Vulnerabilidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RespostaTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    private Maquina $m;

    private ?string $t = null;

    private const CALMO = ['isolada' => false, 'bloqueios' => [], 'pastas' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $this->m = $this->maquina('a', $this->t);
        Ajuste::gravar(['wa_ativo' => '1', 'wa_severidade' => 'critica', 'wa_destinos' => '5541900000001']);
    }

    private function maquina(string $id, ?string &$token = null): Maquina
    {
        $x = CodigoAtivacao::gerarTexto();
        CodigoAtivacao::create(['cliente_id' => $this->c->id, 'hash' => CodigoAtivacao::hashDe($x), 'final' => 'AAAA', 'limite_usos' => 1, 'expira_em' => now()->addDay()]);
        $r = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('/api/v1/ativar', ['codigo' => $x, 'identificador' => str_repeat($id, 64), 'nome' => 'SRV-'.$id, 'sistema' => 'windows', 'tipo' => 'servidor', 'versao_app' => '1.4.0']);
        $token = $r->json('token');

        return Maquina::where('uuid', $r->json('uuid'))->sole();
    }

    private function ligar(array $x = []): void
    {
        $this->c->forceFill(['protecao' => $x + ['ransomware' => 'isolar', 'bloquear' => true, 'corrigir' => true, 'ia' => true]])->save();
    }

    private function contato(array $prot = self::CALMO, array $extra = [])
    {
        $this->app['cache']->flush();

        return $this->withToken($this->t)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('https://localhost/api/v1/status', $extra + ['versao_app' => '1.4.0', 'nome' => 'SRV-a', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]], 'protecao' => $prot])->assertOk();
    }

    private function como(string $papel = 'admin'): User
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);

        return $u;
    }

    private function ataque(string $ip, int $n = 12): array
    {
        return ['eventos' => [['tipo' => 'login_falha', 'usuario' => 'admin', 'ip' => $ip, 'quantidade' => $n]]];
    }

    private function rb(array $x = []): Dispositivo
    {
        return Dispositivo::create($x + ['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'integracao' => 'routeros', 'permite_acoes' => true]);
    }

    public function test_desligada_nao_muda_nada(): void
    {
        $this->contato(self::CALMO, $this->ataque('203.0.113.9'))->assertJsonPath('protecao', null);
        $this->assertSame(0, Protecao::count());
    }

    public function test_ransomware_isolado_pelo_app_volta_ou_mantem(): void
    {
        $this->ligar();
        $this->contato()->assertJsonPath('protecao.ransomware', 'isolar')->assertJsonPath('protecao.isolar', false);
        $iso = ['isolada' => true, 'local' => true, 'motivo' => 'isca alterada', 'bloqueios' => []];
        $r = $this->contato($iso, ['eventos' => [['tipo' => 'ransomware', 'detalhe' => 'isca alterada', 'quantidade' => 1]]]);
        // A mesma resposta já confirma o isolamento: o app não pode se soltar.
        $r->assertJsonPath('protecao.isolar', true);
        $p = Protecao::sole();
        $this->assertSame(['isolar', 'ativa', 'app'], [$p->tipo, $p->estado, $p->origem]);
        $this->assertSame('Sinal de ransomware: isca alterada', Incidente::find($p->incidente_id)->titulo);
        $this->assertTrue(Aviso::where('texto', 'like', '%Voltar ou manter%')->exists());
        $this->como('visualizador');
        $this->get('/protecao')->assertOk()->assertSee('Computador isolado')->assertDontSee('Voltar ao estado anterior');
        $this->post("/protecao/{$p->id}", ['decisao' => 'voltar'])->assertForbidden();
        $this->como('tecnico');
        $this->get('/protecao')->assertOk()->assertSee('Voltar ao estado anterior')->assertDontSee('Resposta automática por cliente');
        $this->post("/protecao/{$p->id}", ['decisao' => 'manter'])->assertSessionHasNoErrors();
        $this->contato(['local' => false] + $iso)->assertJsonPath('protecao.isolar', true);
        $this->post("/protecao/{$p->id}", ['decisao' => 'voltar'])->assertSessionHasNoErrors();
        $this->contato(['local' => false] + $iso)->assertJsonPath('protecao.isolar', false);
        $this->assertSame('desfazendo', $p->fresh()->estado);
        $this->contato();
        $this->assertSame('desfeita', $p->fresh()->estado);
        $this->post("/protecao/{$p->id}", ['decisao' => 'voltar'])->assertStatus(422);
        // Liberada na frente do computador.
        $this->contato($iso);
        $this->contato(['liberada' => true] + self::CALMO)->assertJsonPath('protecao.isolar', false);
        $this->assertSame(0, Protecao::whereIn('estado', Protecao::VALENDO)->count());
        $this->m->update(['nunca_isolar' => true]);
        $this->contato()->assertJsonPath('protecao.ransomware', 'avisar');
    }

    public function test_desligar_so_com_isolar_e_avisa(): void
    {
        $this->ligar();
        $this->contato()->assertJsonPath('protecao.desligar', false);
        $this->como();
        $this->post("/protecao/clientes/{$this->c->id}", ['ligada' => 1, 'ransomware' => 'avisar', 'desligar' => 1])->assertSessionHasNoErrors();
        $this->contato()->assertJsonPath('protecao.desligar', false);
        $this->post("/protecao/clientes/{$this->c->id}", ['ligada' => 1, 'ransomware' => 'isolar', 'desligar' => 1])->assertSessionHasNoErrors();
        $this->get('/protecao')->assertOk()->assertSee('Desligar o computador se a criptografia continuar');
        $iso = ['isolada' => true, 'local' => true, 'motivo' => 'isca alterada', 'bloqueios' => []];
        $this->contato($iso, ['eventos' => [['tipo' => 'ransomware', 'detalhe' => 'isca alterada', 'quantidade' => 1]]])->assertJsonPath('protecao.desligar', true);
        $this->contato($iso, ['eventos' => [['tipo' => 'ransomware_desligou', 'detalhe' => '20 documentos renomeados', 'quantidade' => 1]]])->assertOk();
        $i = Incidente::where('tipo', 'ransomware_off')->sole();
        $this->assertSame(['critica', 'Computador desligado para parar a criptografia: 20 documentos renomeados'], [$i->severidade, $i->titulo]);
        $this->assertTrue(Aviso::where('texto', 'like', '%desligado para parar%')->exists());
        $this->m->update(['nunca_isolar' => true]);
        $this->contato($iso)->assertJsonPath('protecao.desligar', false);
    }

    public function test_ataque_de_senha_bloqueia_na_maquina_e_no_roteador_e_vence(): void
    {
        $this->ligar();
        $d = $this->rb();
        $this->rb(['nome' => 'Sem permissão', 'permite_acoes' => false]);
        $r = $this->contato(self::CALMO, $this->ataque('203.0.113.9'));
        $r->assertJsonPath('protecao.bloqueios', ['203.0.113.9'])->assertJsonPath('comandos.0.tipo', 'mikrotik_bloquear_ip')->assertJsonPath('comandos.0.parametros.ip', '203.0.113.9');
        $this->assertSame(2, Protecao::count());
        $this->assertSame(1, Aviso::where('texto', 'like', '%IP 203.0.113.9%Voltar ou manter%')->count());
        $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $r->json('comandos.0.id'), 'ok' => true, 'texto' => 'Concluído'])->assertOk();
        $this->contato(['bloqueios' => ['203.0.113.9']] + self::CALMO, $this->ataque('203.0.113.9'));
        $this->assertSame(['ativa'], Protecao::pluck('estado')->unique()->all());
        $this->assertSame(2, Protecao::count());
        $this->travel(25)->hours();
        $this->artisan('sj:protecao');
        $this->contato(['bloqueios' => ['203.0.113.9']] + self::CALMO)->assertJsonPath('protecao.bloqueios', [])->assertJsonPath('comandos.0.tipo', 'mikrotik_liberar_ip');
        $this->contato();
        $this->assertSame('desfeita', Protecao::where('maquina_id', $this->m->id)->sole()->estado);
        $this->assertSame('desfazendo', Protecao::where('dispositivo_id', $d->id)->sole()->estado);
    }

    public function test_app_antigo_nao_recebe_acao(): void
    {
        $this->ligar();
        $this->rb();
        $this->m->update(['versao_app' => '1.2.0']);
        $this->contato(self::CALMO, ['versao_app' => '1.2.0'] + $this->ataque('203.0.113.9'));
        $this->assertSame(0, Protecao::count());
        $this->contato(self::CALMO);
        $this->contato(self::CALMO, $this->ataque('203.0.113.9'));
        $this->assertSame(2, Protecao::count());
    }

    public function test_nunca_bloqueia_a_propria_equipe_nem_o_cliente(): void
    {
        $this->ligar();
        $this->rb();
        Ajuste::gravar(['prot_nunca' => '192.0.2.0/24']);
        \DB::table('auditoria')->insert(['user_id' => $this->como()->id, 'autor' => 'Admin', 'acao' => 'Entrou', 'ip' => '203.0.113.50', 'criado_em' => now()]);
        foreach (['198.51.100.7', '192.0.2.8', '203.0.113.50', '10.0.0.1', '127.0.0.1'] as $ip) {
            $this->contato(self::CALMO, $this->ataque($ip));
        }
        $this->assertSame(0, Protecao::count());
        // De dentro da rede: só na máquina atacada, nunca no roteador.
        $this->contato(self::CALMO, $this->ataque('10.0.0.77'));
        $this->assertSame([$this->m->id], Protecao::pluck('maquina_id')->all());
    }

    public function test_ia_escolhe_so_na_lista_e_com_certeza(): void
    {
        $this->ligar(['bloquear' => false]);
        Ajuste::gravar(['ia_ativo' => '1', 'ia_chave' => 'k', 'ia_limite' => '10']);
        $diz = function (string $j) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => $j]]])]);
            $this->artisan('sj:protecao');
        };
        $novo = fn ($t) => Incidente::create(['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'tipo' => $t, 'categoria' => 'seguranca', 'severidade' => 'critica', 'titulo' => "Ameaça $t de 203.0.113.9", 'aberto_em' => now()]);
        $i = $novo('a');
        // Bloquear está desligado neste cliente: a IA não pode escolher isso.
        $diz('{"acao":"bloquear_ip","certeza":99,"motivo":"x"}');
        $this->assertSame(0, Protecao::count());
        $this->assertStringContainsString('não conseguiu avaliar', $i->itens()->value('texto'));
        $novo('b');
        $diz('{"acao":"isolar","certeza":60,"motivo":"fraco"}');
        $this->assertSame(0, Protecao::count());
        $novo('c');
        $diz("Claro:\n{\"acao\":\"isolar\",\"certeza\":95,\"motivo\":\"cavalo de troia em execução\"}");
        $p = Protecao::sole();
        $this->assertSame(['ia', 'aplicando', 'IA: cavalo de troia em execução'], [$p->origem, $p->estado, $p->motivo]);
        $this->contato()->assertJsonPath('protecao.isolar', true);
        $diz('{"acao":"isolar","certeza":95,"motivo":"x"}');
        Http::assertNothingSent();
        // Depois que alguém voltou, o sistema não insiste no mesmo dia.
        $this->como('tecnico');
        $this->post("/protecao/{$p->id}", ['decisao' => 'voltar']);
        $this->contato();
        $novo('d');
        $diz('{"acao":"isolar","certeza":99,"motivo":"de novo"}');
        $this->assertSame(1, Protecao::count());
    }

    public function test_freio_de_isolamentos(): void
    {
        $this->ligar();
        $r = app(\App\Services\Resposta::class);
        $n = 0;
        foreach (['b', 'c', 'd', 'e'] as $x) {
            $n += (int) (bool) $r->agir('isolar', $this->maquina($x), '', 'teste', 'ia');
        }
        $this->assertSame(3, $n);
        $this->como();
        $this->contato();
        $this->post("/maquinas/{$this->m->uuid}/protecao", ['acao' => 'isolar'])->assertSessionHasNoErrors();
        $this->contato(['isolada' => true, 'bloqueios' => []]);
        $this->assertSame('mantida', Protecao::where('maquina_id', $this->m->id)->sole()->estado);
    }

    private const RUIM = "# 2026-12-31 by RouterOS 6.45.9\n# serial number = ABC123\n/interface wireguard\nadd listen-port=13231 name=wg1 private-key=\"SEGREDO=\"\n/ip dns\nset allow-remote-requests=yes servers=8.8.8.8\n/ip firewall filter\nadd action=accept chain=input dst-port=8291 \\\n    protocol=tcp\nadd action=accept chain=forward\n/ip firewall nat\nadd action=masquerade chain=srcnat out-interface=ether1\nadd action=dst-nat chain=dstnat dst-port=33899 in-interface=ether1 protocol=tcp to-addresses=192.168.0.10 to-ports=3389\n/ip service\nset ftp disabled=yes\nset api address=192.168.0.0/24\n/ip socks\nset enabled=yes\n/ppp secret\nadd name=joao password=senha123 remote-address=203.0.113.4\n/tool bandwidth-server\nset enabled=no\n";

    private const BOA = "# by RouterOS 7.16.1\n/ip dns\nset allow-remote-requests=yes\n/ip firewall filter\nadd action=accept chain=input connection-state=established,related,untracked\nadd action=accept chain=input protocol=icmp\nadd action=accept chain=input dst-port=13231 protocol=udp\nadd action=accept chain=input dst-port=8291 protocol=tcp src-address-list=EQUIPE\nadd action=drop chain=input in-interface-list=!LAN\n/ip firewall nat\nadd action=dst-nat chain=dstnat dst-port=443 protocol=tcp to-addresses=192.168.0.10\nadd action=dst-nat chain=dstnat dst-port=3389 protocol=tcp src-address-list=EQUIPE to-addresses=192.168.0.10\n/ip service\nset telnet disabled=yes\nset ftp disabled=yes\n/tool bandwidth-server\nset enabled=no\n";

    public function test_analise_do_mikrotik(): void
    {
        $v = new Vulnerabilidades;
        $l = array_column($v->mikrotik(self::RUIM), 'risco', 'codigo');
        foreach (['sem_firewall', 'telnet', 'gestao_aberta', 'dns_aberto', 'socks', 'porta_perigosa', 'versao'] as $k) {
            $this->assertArrayHasKey($k, $l);
        }
        $this->assertArrayNotHasKey('ftp', $l);
        $this->assertStringContainsString('winbox (8291)', $l['gestao_aberta']);
        $this->assertStringNotContainsString('api (8728)', $l['gestao_aberta']);
        $this->assertStringContainsString('Área de Trabalho Remota em 192.168.0.10 (porta externa 33899)', $l['porta_perigosa']);
        $this->assertSame([], $v->mikrotik(self::BOA));
        // Winbox liberado para todos antes da regra que barra.
        $x = str_replace(' src-address-list=EQUIPE'."\nadd action=drop", "\nadd action=drop", self::BOA);
        $this->assertSame(['gestao_aberta'], array_column($v->mikrotik($x), 'codigo'));
        // Fechado pela nossa correção.
        $x = "/ip firewall raw\nadd action=drop chain=prerouting comment=SJ-PROTECAO-dns dst-address-type=local dst-port=53 protocol=udp src-address-list=!SJ-REDES\n".self::RUIM;
        $this->assertNotContains('dns_aberto', array_column($v->mikrotik($x), 'codigo'));
        $s = Vulnerabilidades::limpar(self::RUIM);
        foreach (['SEGREDO', 'senha123', 'ABC123', '203.0.113.4', '8.8.8.8'] as $k) {
            $this->assertStringNotContainsString($k, $s);
        }
        $this->assertStringContainsString('192.168.0.10', $s);
    }

    public function test_analise_do_opnsense(): void
    {
        $x = '<?xml version="1.0"?><opnsense><system><webgui><protocol>http</protocol></webgui><ssh><enabled>enabled</enabled><permitrootlogin>1</permitrootlogin><passwordauth>1</passwordauth></ssh><user><name>root</name><password>$2y$HASH</password></user></system>'
            .'<filter><rule><type>pass</type><interface>wan</interface><source><any>1</any></source><destination><network>wanip</network><port>80</port></destination></rule><rule><disabled>1</disabled><type>pass</type><interface>wan</interface><source><any>1</any></source><destination><any>1</any></destination></rule></filter>'
            .'<nat><rule><interface>wan</interface><source><any>1</any></source><destination><network>wanip</network><port>445</port></destination><target>192.168.0.5</target><local-port>445</local-port></rule></nat></opnsense>';
        $v = new Vulnerabilidades;
        $this->assertEqualsCanonicalizing(['gui_http', 'ssh_root', 'gestao_aberta', 'porta_perigosa', 'sem_ids'], array_column($v->opnsense($x), 'codigo'));
        $this->assertStringNotContainsString('HASH', Vulnerabilidades::limpar($x));
        $this->assertSame([], $v->opnsense('<!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]><opnsense>&x;</opnsense>'));
        $this->assertSame([], $v->opnsense('lixo'));
    }

    public function test_correcao_automatica_guarda_o_anterior_e_volta(): void
    {
        $this->ligar();
        $d = $this->rb();
        Copia::create(['dispositivo_id' => $d->id, 'hash' => 'x', 'conteudo' => self::RUIM, 'tamanho' => 10]);
        $this->artisan('sj:vulnerabilidades')->assertSuccessful();
        $this->assertStringContainsString('Configuração vulnerável', Incidente::where('categoria', 'vulnerabilidade')->sole()->titulo);
        $this->assertEqualsCanonicalizing(['telnet', 'socks', 'dns_aberto'], Protecao::pluck('valor')->all());
        $this->artisan('sj:vulnerabilidades');
        $this->assertSame(3, Protecao::count());
        $c = collect($this->contato()->json('comandos'))->first(fn ($x) => $x['parametros']['codigo'] === 'telnet');
        $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $c['id'], 'ok' => true, 'texto' => 'Concluído', 'anterior' => 'false'])->assertOk();
        $p = Protecao::where('valor', 'telnet')->sole();
        $this->assertSame(['ativa', 'false'], [$p->estado, $p->anterior]);
        $this->como();
        $this->get("/dispositivos/{$d->id}/analise")->assertOk()->assertSee('Decidir em Proteção')->assertSee('Fechar a administração para a internet');
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertSee('Análise de vulnerabilidades');
        $this->post("/protecao/{$p->id}", ['decisao' => 'voltar']);
        $c = collect($this->contato()->json('comandos'))->firstWhere('tipo', 'mikrotik_voltar');
        $this->assertSame(['codigo' => 'telnet', 'anterior' => 'false'], $c['parametros']);
        $this->withToken($this->t)->postJson('/api/v1/resultado', ['id' => $c['id'], 'ok' => false, 'texto' => 'sem resposta'])->assertOk();
        $this->assertSame(['ativa', 'Não voltou: sem resposta'], [$p->fresh()->estado, $p->fresh()->erro]);
        $this->post("/dispositivos/{$d->id}/corrigir", ['codigo' => 'gestao_aberta'])->assertSessionHasNoErrors();
        $this->post("/dispositivos/{$d->id}/corrigir", ['codigo' => 'versao'])->assertForbidden();
        $this->post("/dispositivos/{$d->id}/corrigir", ['codigo' => 'inventado'])->assertSessionHasErrors('codigo');
        Ajuste::gravar(['ia_ativo' => '1', 'ia_chave' => 'k']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Revise <b> a NAT']]])]);
        $this->post("/dispositivos/{$d->id}/analise", ['ia' => 1])->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => ! str_contains($r->body(), 'senha123') && ! str_contains($r->body(), 'SEGREDO'));
        $this->get("/dispositivos/{$d->id}/analise")->assertSee('Revise <b> a NAT');
        $this->assertNotNull(AnaliseConfig::sole()->ia_em);
    }

    public function test_fraqueza_do_windows_corrige_so_o_que_e_seguro(): void
    {
        $this->ligar();
        $f = ['fraquezas' => [['codigo' => 'autorun', 'fraco' => true], ['codigo' => 'smb1', 'fraco' => true], ['codigo' => 'llmnr', 'fraco' => false]]] + self::CALMO;
        $this->contato($f)->assertJsonPath('comandos.0.tipo', 'fraqueza_corrigir')->assertJsonPath('comandos.0.parametros.codigo', 'autorun')->assertJsonCount(1, 'comandos');
        $this->como();
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertSee('SMBv1 ligado')->assertSee('Desligar o SMBv1');
        $this->post("/maquinas/{$this->m->uuid}/protecao", ['acao' => 'corrigir', 'codigo' => 'smb1'])->assertSessionHasNoErrors();
        $this->post("/maquinas/{$this->m->uuid}/protecao", ['acao' => 'corrigir', 'codigo' => 'uac'])->assertSessionHasErrors('codigo');
        $this->put("/maquinas/{$this->m->uuid}", ['tipo' => 'servidor', 'pastas_protegidas' => "D:\\Dados\\\nC:/x\n/srv/a\n..\\x"])->assertSessionHasNoErrors();
        $this->assertSame(['D:\\Dados', '/srv/a'], $this->m->fresh()->pastas_protegidas);
        // Comando que nunca voltou vira falha.
        Comando::query()->update(['estado' => 'erro', 'resultado' => 'Expirou']);
        $this->artisan('sj:protecao');
        $this->assertSame(['falhou'], Protecao::pluck('estado')->unique()->all());
        $this->post("/protecao/clientes/{$this->c->id}", [])->assertSessionHasNoErrors();
        $this->assertNull($this->c->fresh()->protecao);
        $this->como('tecnico');
        $this->post("/protecao/clientes/{$this->c->id}", ['ligada' => 1])->assertForbidden();
        $this->post("/maquinas/{$this->m->uuid}/protecao", ['acao' => 'isolar'])->assertForbidden();
    }
}

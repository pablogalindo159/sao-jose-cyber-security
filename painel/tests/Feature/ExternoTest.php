<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Dominio;
use App\Models\Endereco;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\AcessosVpn;
use App\Services\Externo;
use App\Services\Paises;
use App\Services\Sonda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** DNS e portas de mentira; o resto é o código de verdade. */
class SondaFalsa extends Sonda
{
    public array $abertas = [];

    public array $registros = [];

    public bool $internet = true;

    public ?string $cert = null;

    public function portas(string $ip, array $portas, float $segundos = 4): array
    {
        $l = array_intersect($portas, $this->abertas);
        sort($l);

        return $l;
    }

    public function dns(string $nome, int $tipo): ?array
    {
        $r = $this->registros["$tipo $nome"] ?? [];

        return $r === false ? null : $r;
    }

    public function temInternet(): bool
    {
        return $this->internet;
    }

    public function certificado(string $host): ?string
    {
        return $this->cert;
    }
}

class ExternoTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    private Maquina $m;

    private SondaFalsa $s;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $this->m = Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $this->c->id, 'identificador' => str_repeat('a', 64), 'token_hash' => hash('sha256', str_repeat('t', 64)), 'nome' => 'SRV', 'tipo' => 'servidor', 'sistema' => 'windows', 'versao_app' => '1.16.0', 'visto_em' => now(), 'ip_publico' => '200.1.2.3'])->fresh();
        $this->app->instance(Sonda::class, $this->s = new SondaFalsa);
        config(['externo.paises' => sys_get_temp_dir().'/sjp'.bin2hex(random_bytes(5))]);
    }

    protected function tearDown(): void
    {
        @unlink(config('externo.paises'));
        parent::tearDown();
    }

    private function como(string $papel): void
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function estado(array $x = [])
    {
        $this->app['cache']->flush();

        return $this->withToken(str_repeat('t', 64))->postJson('http://localhost/api/v1/status', $x + ['versao_app' => '1.16.0', 'nome' => 'SRV', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]]])->assertOk();
    }

    private function abertos(string $tipo): int
    {
        return Incidente::whereNull('resolvido_em')->where('tipo', 'like', $tipo)->count();
    }

    public function test_porta_aberta_avisa_aceita_e_fecha(): void
    {
        $this->como('visualizador');
        $this->post('/externo/enderecos', ['cliente_id' => $this->c->id, 'nome' => 'Loja', 'endereco' => '200.1.2.3'])->assertForbidden();
        $this->como('tecnico');
        foreach (['192.168.0.1', '127.0.0.1', '100.64.1.1', '169.254.1.1', '10.0.0.5'] as $ip) {
            $this->post('/externo/enderecos', ['cliente_id' => $this->c->id, 'nome' => 'Loja', 'endereco' => $ip])->assertSessionHasErrors('endereco');
        }
        $this->s->abertas = [443, 3389];
        $this->post('/externo/enderecos', ['cliente_id' => $this->c->id, 'nome' => 'Loja', 'endereco' => '200.1.2.3'])->assertSessionHasNoErrors();
        $e = Endereco::sole();
        $this->assertSame([443, 3389], $e->dados['abertas']);
        $this->assertSame('critica', Incidente::where('tipo', "px:{$e->id}:3389")->sole()->severidade);
        $this->get('/externo?cliente='.$this->c->id)->assertOk()->assertSee('2 portas abertas')->assertSee('Área de Trabalho Remota');
        $this->post("/externo/enderecos/{$e->id}/porta", ['porta' => 443, 'certa' => 1]);
        $this->assertSame(1, $this->abertos('px:%'));
        $this->s->abertas = [443];
        $this->artisan('sj:externo')->assertSuccessful();
        $this->assertSame(0, $this->abertos('px:%'));
        // Segurança avisa mesmo em manutenção; remover leva os alertas junto.
        $this->s->abertas = [445];
        $this->post("/externo/enderecos/{$e->id}/testar");
        $this->assertSame(1, $this->abertos('px:%'));
        $this->delete("/externo/enderecos/{$e->id}");
        $this->assertSame(0, $this->abertos('px:%'));
    }

    public function test_ip_do_computador_so_vale_se_for_de_agora(): void
    {
        $e = Endereco::create(['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'Loja']);
        $this->s->abertas = [3389];
        app(Externo::class)->portas($e);
        $this->assertSame('200.1.2.3', $e->dados['ip']);
        $this->m->update(['visto_em' => now()->subHour()]);
        $this->s->abertas = [];
        app(Externo::class)->portas($e->fresh());
        $this->assertSame(1, $this->abertos('px:%'));
        // Cliente sem autorização não é testado.
        $this->c->update(['autorizado_em' => null]);
        $this->como('tecnico');
        $this->post("/externo/enderecos/{$e->id}/testar")->assertForbidden();
    }

    public function test_conexao_de_verdade(): void
    {
        $a = stream_socket_server('tcp://127.0.0.1:0');
        $b = stream_socket_server('tcp://127.0.0.1:0');
        $p = (int) substr(strrchr(stream_socket_get_name($a, false), ':'), 1);
        $q = (int) substr(strrchr(stream_socket_get_name($b, false), ':'), 1);
        fclose($b);
        $this->assertSame([$p], (new Sonda)->portas('127.0.0.1', [$p, $q], 2));
    }

    public function test_site_dominio_e_email(): void
    {
        $this->s->registros = [DNS_A.' www.empresa.com.br' => [['ip' => '200.9.9.9']], DNS_MX.' empresa.com.br' => [['target' => 'mx.x.com']], DNS_TXT.' empresa.com.br' => [['txt' => 'google-site-verification=x']]];
        $this->s->cert = now()->addDays(10)->toDateTimeString();
        $cod = 200;
        $vence = now()->addDays(5)->toIso8601String();
        Http::fake(function ($r) use (&$cod, &$vence) {
            return str_contains($r->url(), 'rdap.registro.br') ? Http::response(['events' => [['eventAction' => 'registration', 'eventDate' => '2015-01-01T00:00:00Z'], ['eventAction' => 'expiration', 'eventDate' => $vence]]]) : Http::response('', $cod);
        });
        $this->como('tecnico');
        $this->post('/externo/dominios', ['cliente_id' => $this->c->id, 'dominio' => 'https://www.Empresa.com.br/contato', 'site' => 'https://www.empresa.com.br/', 'email' => 1])->assertSessionHasNoErrors();
        $d = Dominio::sole();
        $this->assertSame(['empresa.com.br', 'www.empresa.com.br'], [$d->dominio, $d->site]);
        $this->assertSame('critica', Incidente::where('tipo', "dom:{$d->id}")->sole()->severidade);
        $this->assertSame('alta', Incidente::where('tipo', "ssl:{$d->id}")->sole()->severidade);
        $this->assertStringContainsString('SPF e DMARC', Incidente::where('tipo', "mail:{$d->id}")->sole()->titulo);
        $this->get('/externo?cliente='.$this->c->id)->assertOk()->assertSee('No ar')->assertSee('v=DMARC1');

        // Uma falha não avisa; sem internet no painel, ninguém leva a culpa.
        $cod = 500;
        $this->artisan('sj:sites');
        $this->assertSame(0, $this->abertos('site:%'));
        $this->s->internet = false;
        $this->artisan('sj:sites');
        $this->assertSame(0, $this->abertos('site:%'));
        $this->s->internet = true;
        $this->artisan('sj:sites');
        $this->assertSame(1, $this->abertos('site:%'));
        $cod = 200;
        $this->artisan('sj:sites');
        $this->assertSame(0, $this->abertos('site:%'));

        // Tudo arrumado: fecha sozinho.
        $vence = now()->addYear()->toIso8601String();
        $this->s->cert = now()->addDays(80)->toDateTimeString();
        $this->s->registros = [DNS_TXT.' empresa.com.br' => [['txt' => 'v=spf1 include:_spf.google.com ~all']], DNS_TXT.' _dmarc.empresa.com.br' => [['txt' => 'v=DMARC1; p=quarantine; rua=mailto:a@b.c']], DNS_TXT.' google._domainkey.empresa.com.br' => [['txt' => 'v=DKIM1; k=rsa; p=MIIB']]] + $this->s->registros;
        $this->artisan('sj:externo')->assertSuccessful();
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->count());
        $this->assertSame(['ok', 'ok', 'ok'], array_map(fn ($k) => $d->fresh()->dados['email'][$k][0], ['spf', 'dkim', 'dmarc']));
        // DNS mudo não vira alerta.
        $this->s->registros[DNS_TXT.' empresa.com.br'] = false;
        $this->artisan('sj:externo');
        $this->assertSame(0, Incidente::whereNull('resolvido_em')->count());
    }

    public function test_regras_do_email(): void
    {
        $x = app(Externo::class);
        $v = function (array $spf, ?string $dmarc) use ($x) {
            $this->s->registros = [DNS_TXT.' a.com' => array_map(fn ($t) => ['txt' => $t], $spf), DNS_TXT.' _dmarc.a.com' => $dmarc ? [['txt' => $dmarc]] : []];
            $r = $x->email('a.com', null);

            return [$r['spf'][0], $r['dmarc'][0]];
        };
        $this->assertSame(['ruim', 'ruim'], $v([], null));
        $this->assertSame(['ruim', 'fraco'], $v(['v=spf1 +all'], 'v=DMARC1; p=none'));
        $this->assertSame(['ruim', 'ok'], $v(['v=spf1 a all'], 'v=DMARC1;p=reject'));
        $this->assertSame(['ruim', 'ok'], $v(['v=spf1 a -all', 'v=spf1 mx -all'], 'v=DMARC1; sp=none; p=reject'));
        $this->assertSame(['fraco', 'fraco'], $v(['v=spf1 a ?all'], 'v=DMARC1; sp=reject'));
        $this->assertSame(['ok', 'ok'], $v(['v=spf1 redirect=_spf.x.com'], 'v=DMARC1; p=quarantine'));
    }

    public function test_acesso_de_outro_pais_e_fora_do_horario(): void
    {
        Http::fake(['*' => function ($r) {
            return Http::response(str_contains($r->url(), 'delegated-lacnic') ? "2|lacnic|20270101|9|19870101|20270101|-0300\nlacnic|*|ipv4|*|3|summary\nlacnic|BR|ipv4|200.1.0.0|65536|20000101|allocated\nlacnic|ZZ|ipv4|200.2.0.0|65536||reserved\nlacnic|BR|ipv6|2804::|32|20000101|allocated\n" : "x|RU|ipv4|".['arin' => '5.0.0.0', 'ripencc' => '45.1.0.0', 'apnic' => '27.0.0.0', 'afrinic' => '41.0.0.0'][explode('/', $r->url())[5]]."|256|20000101|allocated\n");
        }]);
        $this->artisan('sj:paises')->assertSuccessful();
        $p = app(Paises::class);
        $this->assertSame(['BR', 'BR', null, 'RU', null, null], array_map(fn ($i) => $p->de($i), ['200.1.0.0', '200.1.255.255', '200.2.0.0', '45.1.0.255', '192.168.0.1', '2804::1']));

        $this->travelTo('2026-06-10 14:00:00');
        $ev = fn ($u, $ip) => $this->estado(['eventos' => [['tipo' => 'login_ok', 'usuario' => $u, 'ip' => $ip, 'detalhe' => 'Área de Trabalho Remota', 'quantidade' => 1]]]);
        $ev('ana', '200.1.5.5');
        $this->assertSame(0, Incidente::count());
        $ev('ana', '45.1.0.9');
        $i = Incidente::sole();
        $this->assertSame('critica', $i->severidade);
        $this->assertStringContainsString('Rússia', $i->titulo);
        $this->travelTo('2026-06-10 23:30:00');
        $ev('ana', '200.1.5.5');
        $this->assertSame('alta', Incidente::where('tipo', 'like', 'hora:%')->sole()->severidade);
        $ev('beto', '192.168.0.9');
        $this->assertSame(1, Incidente::where('tipo', 'like', 'hora:%')->where('severidade', 'media')->count());

        // Turno da noite, fim de semana e liberados, pela tela do cliente.
        Incidente::query()->delete();
        $this->como('tecnico');
        $this->put("/clientes/{$this->c->id}", ['nome' => 'Cliente A', 'ativo' => 1, 'autorizado_em' => '2026-01-01', 'acesso_avisar' => 1, 'acesso_ini' => '20:00', 'acesso_fim' => '05:00', 'acesso_livres' => "Ana\n"])->assertSessionHasNoErrors();
        $ev('beto', '200.1.5.5');
        $ev('ANA', '45.1.0.9');
        $this->assertSame(0, Incidente::count());
        $this->travelTo('2026-06-13 23:00:00'); // sábado
        $d = Dispositivo::create(['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'FW', 'tipo' => 'pfsense', 'ip' => '10.0.0.1', 'integracao' => 'pfsense']);
        app(AcessosVpn::class)->registrar($d, [['nome' => 'beto', 'ip' => '200.1.5.5', 'desde' => now()->subMinute()->timestamp], ['nome' => 'velho', 'ip' => '200.1.5.6', 'desde' => now()->subDay()->timestamp]]);
        $this->assertStringContainsString('VPN fora do horário', Incidente::sole()->titulo);
        $this->get("/clientes/{$this->c->id}/editar")->assertOk()->assertSee('20:00');
    }

    public function test_nobreak_do_computador_e_da_rede(): void
    {
        $this->estado(['nobreak' => ['bateria' => true, 'pct' => 80, 'minutos' => 20]])->assertJsonPath('nobreak', null);
        $this->assertSame('alta', Incidente::where('tipo', 'nobreak')->sole()->severidade);
        $this->estado(['nobreak' => ['bateria' => true, 'pct' => 20]]);
        $this->assertSame('critica', Incidente::where('tipo', 'nobreak')->sole()->severidade);
        $this->estado(['nobreak' => ['bateria' => false, 'pct' => 20, 'trocar' => true]]);
        $this->assertSame(0, $this->abertos('nobreak'));
        $this->assertSame(1, $this->abertos('nb_trocar'));
        $this->estado();
        $this->assertSame(0, $this->abertos('nb_trocar'));
        $this->assertNull($this->m->fresh()->nobreak_estado);

        $d = Dispositivo::create(['cliente_id' => $this->c->id, 'maquina_id' => $this->m->id, 'nome' => 'APC', 'tipo' => 'nobreak', 'ip' => '10.0.0.9', 'integracao' => 'snmp', 'int_senha' => 'public']);
        $f = ['tipo' => 'servidor', 'nb_regra' => 'pct', 'nb_valor' => 30, 'nb_fonte' => $d->id];
        $this->como('tecnico');
        $this->put("/maquinas/{$this->m->uuid}", $f);
        $this->assertNull($this->m->fresh()->nobreak);
        $this->como('admin');
        $this->put("/maquinas/{$this->m->uuid}", ['nb_valor' => 95] + $f)->assertSessionHasErrors('nb_valor');
        $this->put("/maquinas/{$this->m->uuid}", $f)->assertSessionHasNoErrors();
        // Sem HTTPS não entrega a comunidade, e por isso nem a regra.
        $this->estado()->assertJsonPath('nobreak', null);
        config(['sj.credenciais_sem_https' => true]);
        $this->estado()->assertJsonPath('nobreak.pct', 30)->assertJsonPath('nobreak.alvo.ip', '10.0.0.9')->assertJsonPath('nobreak.alvo.senha', 'public');
        $this->get("/maquinas/{$this->m->uuid}")->assertOk()->assertSee('pelo nobreak da rede APC');

        $this->estado(['detalhes' => [['id' => $d->id, 'dados' => ['nobreak' => ['bateria' => true, 'pct' => 50, 'minutos' => 9]]]]]);
        $this->assertSame($d->id, Incidente::whereNull('resolvido_em')->where('tipo', 'nobreak')->sole()->dispositivo_id);
        $this->get("/dispositivos/{$d->id}")->assertOk()->assertSee('Na bateria');
        $this->estado(['eventos' => [['tipo' => 'energia_desligou', 'detalhe' => 'sem energia há 9 min', 'quantidade' => 1]]]);
        $this->assertSame(1, $this->abertos('energia'));
        $d->delete();
        $this->estado()->assertJsonPath('nobreak', null);
        $this->get("/maquinas/{$this->m->uuid}")->assertSee('a regra está parada');
    }
}

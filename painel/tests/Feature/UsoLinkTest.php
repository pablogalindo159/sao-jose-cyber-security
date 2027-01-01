<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\UsoLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UsoLinkTest extends TestCase
{
    use RefreshDatabase;

    private Dispositivo $d;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-20 15:03:00', config('app.timezone')));
        $c = Cliente::create(['nome' => 'A', 'autorizado_em' => now(), 'ativo' => true]);
        $m = Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $c->id, 'identificador' => str_repeat('a', 64), 'token_hash' => str_repeat('b', 64), 'nome' => 'SRV', 'tipo' => 'servidor', 'sistema' => 'windows', 'versao_app' => '1.1.0', 'visto_em' => now()]);
        $this->d = Dispositivo::create(['cliente_id' => $c->id, 'maquina_id' => $m->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'integracao' => 'routeros', 'interface_principal' => 'ether1', 'link_down' => 300, 'link_up' => 100]);
        Ajuste::gravar(['wa_ativo' => '1', 'wa_severidade' => 'alta', 'wa_destinos' => '5541900000001']);
    }

    /** Preenche de $de até $ate com esse uso, em Mbps. */
    private function uso(string $de, string $ate, float $down, float $up = 5): void
    {
        for ($t = Carbon::parse($de, config('app.timezone')); $t->lt(Carbon::parse($ate, config('app.timezone'))); $t->addMinutes(10)) {
            DB::table('trafego')->updateOrInsert(['dispositivo_id' => $this->d->id, 'inicio' => $t->format('Y-m-d H:i:s')], ['rx' => $down * 1e6 * 2, 'tx' => $up * 1e6 * 2, 'amostras' => 2]);
        }
    }

    public function test_alerta_e_lista_dizem_qual_computador_usa_mais(): void
    {
        config(['sj.intervalo_status' => 60]);
        $c = $this->d->cliente;
        $srv = Maquina::sole();
        $novo = fn (string $n, string $h) => Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $c->id, 'identificador' => str_repeat($h, 64), 'token_hash' => str_repeat($h, 64), 'nome' => $n, 'tipo' => 'estacao', 'sistema' => 'windows', 'versao_app' => '1.10.0', 'visto_em' => now()]);
        $caixa = $novo('CAIXA-01', 'c');
        $velho = $novo('ANTIGO', 'd');
        $outro = Cliente::create(['nome' => 'B', 'autorizado_em' => now(), 'ativo' => true]);
        $alheio = Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $outro->id, 'identificador' => str_repeat('e', 64), 'token_hash' => str_repeat('e', 64), 'nome' => 'DE-OUTRO', 'tipo' => 'estacao', 'sistema' => 'windows', 'versao_app' => '1.10.0', 'visto_em' => now()]);
        foreach (range(1, 62) as $i) {
            $b = ['cpu' => 1, 'memoria' => 1, 'disco' => 1, 'registrado_em' => now()->subMinutes($i)];
            $srv->metricas()->create($b + ['rx' => 12e6, 'tx' => 80e6]);
            $caixa->metricas()->create($b + ['rx' => 250e6, 'tx' => 0.2e6]);
            $velho->metricas()->create($b);
            $alheio->metricas()->create($b + ['rx' => 900e6, 'tx' => 1e6]);
        }
        $this->uso('2027-01-20 14:00', '2027-01-20 15:00', 290);
        $this->artisan('sj:links');
        $this->assertSame('Link cheio há mais de 1 hora: download em 97% do contratado. Mais usavam: CAIXA-01 (250 Mbps) e SRV (12 Mbps)', Incidente::sole()->titulo);

        $u = User::create(['name' => 'V', 'email' => 'v@x.com', 'password' => 'senha12345', 'papel' => 'visualizador', 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
        $this->get("/clientes/{$c->id}/rede?periodo=hora")->assertOk()->assertSeeInOrder(['CAIXA-01', '250 Mbps', '0,2 Mbps', '117,3 GB', 'SRV', '12 Mbps', '80 Mbps'])->assertDontSee('DE-OUTRO')->assertSee('1 computador com o app ficou');
        $this->get("/clientes/{$c->id}/rede?periodo=ano")->assertSessionHasErrors('periodo');
        $this->get("/clientes/{$c->id}")->assertOk()->assertSeeInOrder(['Quem mais usa a rede agora', 'CAIXA-01']);
        $this->get($caixa->link())->assertOk()->assertSee('Rede: download');
        $this->get($velho->link())->assertOk()->assertDontSee('Rede: download');
    }

    public function test_pico_nao_avisa_uma_hora_cheia_avisa(): void
    {
        $this->uso('2027-01-20 14:00', '2027-01-20 15:00', 290);
        $this->uso('2027-01-20 14:30', '2027-01-20 14:40', 200);
        $this->artisan('sj:links');
        $this->assertSame(0, Incidente::count());
        $this->uso('2027-01-20 14:30', '2027-01-20 14:40', 290);
        $this->artisan('sj:links');
        $this->artisan('sj:links');
        $this->assertSame('Link cheio há mais de 1 hora: download em 97% do contratado', Incidente::sole()->titulo);
        $this->assertSame(0, Aviso::count());
        $this->travel(30)->minutes();
        $this->uso('2027-01-20 15:00', '2027-01-20 15:30', 50);
        $this->artisan('sj:links');
        $this->assertNotNull(Incidente::sole()->resolvido_em);
    }

    public function test_recomenda_contratar_so_com_tres_dias_cheios(): void
    {
        $this->uso('2027-01-13 00:00', '2027-01-20 00:00', 60);
        $u = app(UsoLink::class);
        $v = fn () => $u->analisar($this->d->fresh(), today()->subDays(7), today());
        $this->assertSame('suficiente', $v()['veredito']);
        // Picos de 10 minutos todo dia não mudam a conclusão.
        foreach (range(13, 19) as $dia) {
            $this->uso("2027-01-$dia 10:00", "2027-01-$dia 10:10", 299);
        }
        $this->assertSame('suficiente', $v()['veredito']);
        $this->uso('2027-01-14 15:00', '2027-01-14 16:00', 60, 95);
        $this->uso('2027-01-15 15:00', '2027-01-15 16:00', 60, 95);
        $this->assertSame('acompanhar', $v()['veredito']);
        $this->artisan('sj:links --semana');
        $this->assertSame(0, Incidente::count());
        $this->uso('2027-01-18 15:00', '2027-01-18 16:00', 60, 95);
        $this->artisan('sj:links --semana');
        $this->artisan('sj:links --semana');
        $this->assertSame('Contratar mais internet: link cheio em 3 dos últimos 7 dias, mais por volta das 15h', Incidente::sole()->titulo);
        // Vai para o WhatsApp mesmo com o canal configurado só para alertas altos.
        $this->assertSame(1, Aviso::count());
        // Contratou mais: a conta é refeita com a velocidade nova.
        $this->d->update(['link_up' => 300]);
        $this->artisan('sj:links --semana');
        $this->assertNotNull(Incidente::sole()->resolvido_em);
    }

    public function test_mes_com_dias_cheios_espalhados_nao_manda_contratar(): void
    {
        $this->uso('2026-12-20 00:00', '2027-01-20 00:00', 60);
        foreach (['2026-12-21', '2026-12-31', '2027-01-12'] as $dia) {
            $this->uso("$dia 15:00", "$dia 17:00", 290);
        }
        $this->assertSame('acompanhar', app(UsoLink::class)->analisar($this->d->fresh(), now()->subDays(31), now())['veredito']);
    }

    public function test_telas_formulario_e_troca_de_interface(): void
    {
        $this->uso('2027-01-14 00:00', '2027-01-20 15:00', 280);
        $a = User::create(['name' => 'A', 'email' => 'a@x.com', 'password' => 'senha12345', 'papel' => 'admin', 'ativo' => true]);
        $a->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($a)->withSession(['2fa_ok' => $a->id]);
        $this->get('/dispositivos/'.$this->d->id)->assertOk()->assertSee('Uso do link')->assertSee('Contratar mais');
        $q = '?cliente='.$this->d->cliente_id.'&inicio=2027-01-14&fim=2027-01-20';
        $this->get('/relatorios/ver'.$q)->assertOk()->assertSee('Recomendado contratar mais');
        $this->get('/relatorios/pdf'.$q)->assertOk();
        $x = ['nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'maquina_id' => $this->d->maquina_id, 'integracao' => 'routeros', 'link_down' => 300, 'link_up' => 100];
        $u = '/dispositivos/'.$this->d->id;
        $this->put($u, $x)->assertSessionHasErrors('interface_principal');
        $this->put($u, ['link_up' => null, 'interface_principal' => 'ether1'] + $x)->assertSessionHasErrors('link_up');
        $this->artisan('sj:links --semana');
        $this->put($u, ['interface_principal' => 'ether1'] + $x)->assertSessionHasNoErrors();
        $this->assertNull(Incidente::sole()->resolvido_em);
        $this->put($u, ['interface_principal' => 'ether5'] + $x)->assertSessionHasNoErrors();
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        $this->get($u)->assertOk()->assertSee('Medindo');
        $this->put($u, ['link_down' => null, 'link_up' => null] + $x)->assertSessionHasNoErrors();
        $this->get($u)->assertOk()->assertDontSee('Uso do link');
    }
}

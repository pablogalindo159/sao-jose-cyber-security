<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SistemaTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $papel = 'admin', bool $com2fa = true): User
    {
        $u = User::create(['name' => 'Teste', 'email' => $papel.'@x.com', 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        if ($com2fa) {
            $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        }

        return $u->fresh();
    }

    private function logado(string $papel = 'admin'): static
    {
        $u = $this->usuario($papel);

        return $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function cliente(string $nome = 'Cliente A'): Cliente
    {
        return Cliente::create(['nome' => $nome, 'autorizado_em' => now(), 'ativo' => true]);
    }

    private function codigo(Cliente $c, int $usos = 1): string
    {
        $t = CodigoAtivacao::gerarTexto();
        CodigoAtivacao::create(['cliente_id' => $c->id, 'hash' => CodigoAtivacao::hashDe($t), 'final' => substr($t, -4), 'limite_usos' => $usos, 'expira_em' => now()->addDay()]);

        return $t;
    }

    private function ativar(string $codigo, string $id = 'a', string $tipo = 'servidor')
    {
        return $this->postJson('/api/v1/ativar', ['codigo' => $codigo, 'identificador' => str_repeat($id, 64), 'nome' => 'SRV-01', 'sistema' => 'linux', 'tipo' => $tipo, 'versao_app' => '0.1.0']);
    }

    private function enviar(string $token, array $extra = [])
    {
        $this->app['cache']->flush();

        return $this->withToken($token)->postJson('/api/v1/status', $extra + ['versao_app' => '0.1.0', 'nome' => 'SRV-01', 'cpu' => 10, 'memoria' => 40, 'ligada_ha' => 100, 'discos' => [['nome' => '/', 'total' => 1000, 'uso' => 50]]]);
    }

    public function test_paginas_exigem_login_e_segundo_fator(): void
    {
        $this->get('/')->assertRedirect('/entrar');
        $this->actingAs($this->usuario('admin', false))->get('/clientes')->assertRedirect('/2fa/configurar');
        $this->actingAs($this->usuario('tecnico'))->get('/clientes')->assertRedirect('/2fa');
    }

    public function test_codigo_2fa_nao_pode_ser_reutilizado(): void
    {
        $u = $this->usuario();
        $cod = (new Google2FA)->getCurrentOtp($u->totp_segredo);
        $this->actingAs($u)->post('/2fa', ['codigo' => $cod])->assertRedirect('/');
        $this->flushSession();
        $this->actingAs($u->fresh())->post('/2fa', ['codigo' => $cod])->assertSessionHasErrors('codigo');
    }

    public function test_configura_2fa_e_usa_codigo_de_recuperacao_uma_vez(): void
    {
        $u = $this->usuario('admin', false);
        $this->actingAs($u)->get('/2fa/configurar')->assertOk()->assertSee('data:image/svg+xml', false);
        $r = $this->post('/2fa/configurar', ['codigo' => (new Google2FA)->getCurrentOtp($u->fresh()->totp_segredo)])->assertOk();
        preg_match('/[a-f0-9]{5}-[a-f0-9]{5}/', $r->getContent(), $x);
        $this->flushSession();
        $this->actingAs($u->fresh())->post('/2fa', ['codigo' => $x[0]])->assertRedirect('/');
        $this->flushSession();
        $this->actingAs($u->fresh())->post('/2fa', ['codigo' => $x[0]])->assertSessionHasErrors('codigo');
    }

    public function test_login_bloqueia_apos_cinco_erros_e_usuario_inativo(): void
    {
        $u = $this->usuario();
        foreach (range(1, 5) as $_) {
            $this->post('/entrar', ['email' => $u->email, 'password' => 'errada']);
        }
        $this->post('/entrar', ['email' => $u->email, 'password' => 'senha12345'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->usuario('tecnico')->update(['ativo' => false]);
        $this->post('/entrar', ['email' => 'tecnico@x.com', 'password' => 'senha12345'])->assertSessionHasErrors('email');
    }

    public function test_permissoes_por_papel(): void
    {
        $c = $this->cliente();
        $this->logado('visualizador')->get('/clientes')->assertOk();
        $this->post('/clientes', ['nome' => 'X'])->assertForbidden();
        $this->post("/clientes/{$c->id}/codigos", ['limite_usos' => 1, 'dias' => 1])->assertForbidden();
        $this->logado('tecnico')->get('/clientes/novo')->assertOk();
        $this->get('/equipe')->assertForbidden();
        $this->get('/auditoria')->assertForbidden();
    }

    public function test_codigo_exige_autorizacao_do_cliente(): void
    {
        $c = $this->cliente();
        $c->update(['autorizado_em' => null]);
        $this->logado()->post("/clientes/{$c->id}/codigos", ['limite_usos' => 1, 'dias' => 1])->assertSessionHasErrors('codigo');
        $c->update(['autorizado_em' => now()]);
        $this->post("/clientes/{$c->id}/codigos", ['limite_usos' => 1, 'dias' => 1])->assertSessionHas('codigo_novo');
    }

    public function test_ativacao_respeita_limite_validade_e_revogacao(): void
    {
        $c = $this->cliente();
        $cod = $this->codigo($c);
        $this->ativar(strtolower(str_replace('-', ' ', $cod)))->assertCreated()->assertJsonStructure(['uuid', 'token', 'intervalo_status']);
        $this->ativar($cod, 'b')->assertUnprocessable();
        $v = $this->codigo($c);
        CodigoAtivacao::latest('id')->first()->update(['expira_em' => now()->subMinute()]);
        $this->ativar($v, 'c')->assertUnprocessable();
        $r = $this->codigo($c);
        CodigoAtivacao::latest('id')->first()->update(['revogado_em' => now()]);
        $this->ativar($r, 'd')->assertUnprocessable();
        $this->assertSame(1, Maquina::count());
    }

    public function test_mesma_maquina_nao_se_mistura_entre_clientes_e_reativacao_troca_token(): void
    {
        $a = $this->cliente('A');
        $b = $this->cliente('B');
        $t1 = $this->ativar($this->codigo($a))->json('token');
        $this->ativar($this->codigo($b))->assertCreated();
        $this->assertSame(2, Maquina::count());
        $this->enviar($t1)->assertOk();
        $this->assertNull($b->maquinas()->first()->atual);
        $t2 = $this->ativar($this->codigo($a))->json('token');
        $this->assertSame(2, Maquina::count());
        $this->enviar($t1)->assertUnauthorized();
        $this->enviar($t2)->assertOk();
    }

    public function test_cliente_inativo_e_maquina_desvinculada_sao_bloqueados(): void
    {
        $c = $this->cliente();
        $t = $this->ativar($this->codigo($c))->json('token');
        $c->update(['ativo' => false]);
        $this->enviar($t)->assertUnauthorized();
        $c->update(['ativo' => true]);
        $this->logado()->post('/maquinas/'.Maquina::first()->uuid.'/desvincular')->assertRedirect('/maquinas');
        $this->enviar($t)->assertUnauthorized();
        $this->enviar('x')->assertUnauthorized();
    }

    public function test_incidente_abre_com_tolerancia_agrava_e_fecha_sozinho(): void
    {
        $t = $this->ativar($this->codigo($this->cliente()))->json('token');
        $disco = fn ($u) => ['discos' => [['nome' => '/', 'total' => 1000, 'uso' => $u]]];
        $this->enviar($t, $disco(92));
        $this->enviar($t, $disco(92));
        $this->assertSame(0, Incidente::count());
        $this->enviar($t, $disco(92));
        $this->assertSame('media', Incidente::sole()->severidade);
        $this->enviar($t, $disco(97));
        $this->assertSame('critica', Incidente::sole()->severidade);
        $this->enviar($t, $disco(88));
        $this->assertNull(Incidente::sole()->resolvido_em);
        $this->enviar($t, $disco(80));
        $this->assertNotNull(Incidente::sole()->resolvido_em);
    }

    public function test_seguranca_desconhecida_nao_gera_alerta(): void
    {
        $t = $this->ativar($this->codigo($this->cliente()))->json('token');
        $this->enviar($t, ['seguranca' => ['antivirus' => null, 'firewall' => false]])->assertOk();
        $this->assertSame('firewall', Incidente::sole()->tipo);
        $this->enviar($t, ['seguranca' => ['firewall' => true]]);
        $this->assertNotNull(Incidente::sole()->resolvido_em);
    }

    public function test_offline_avisa_so_servidor_e_fecha_ao_voltar(): void
    {
        $c = $this->cliente();
        $t = $this->ativar($this->codigo($c))->json('token');
        $this->ativar($this->codigo($c), 'b', 'estacao');
        $this->travel(10)->minutes();
        $this->artisan('sj:verificar');
        $this->artisan('sj:verificar');
        // As duas do mesmo local pararam juntas: um incidente só.
        $this->assertSame(['local', 'critica'], [Incidente::sole()->tipo, Incidente::sole()->severidade]);
        $this->enviar($t)->assertOk();
        $this->artisan('sj:verificar');
        $this->assertNotNull(Incidente::sole()->resolvido_em);
    }

    public function test_telas_abrem_e_escapam_texto_vindo_do_app(): void
    {
        $t = $this->ativar($this->codigo($this->cliente()))->json('token');
        $this->enviar($t, ['nome' => '<script>x</script>', 'discos' => [['nome' => '/', 'total' => 5 * 10 ** 12, 'uso' => 97]]])->assertOk();
        $this->withToken($t)->postJson('/api/v1/inventario', ['fabricante' => 'Dell', 'programas' => [['nome' => '<b>prog</b>', 'versao' => '1']], 'rede' => [['nome' => 'eth0', 'mac' => 'aa', 'ips' => ['10.0.0.1']]]])->assertOk();
        $m = Maquina::first();
        $this->logado();
        foreach (['/', '/clientes', "/clientes/{$m->cliente_id}", "/clientes/{$m->cliente_id}/editar", '/maquinas?busca=SCRIPT', "/maquinas/{$m->uuid}", '/incidentes', '/incidentes?ver=todos', '/unidades', '/dispositivos', '/dispositivos/novo', '/buscar?q=srv', '/instalacao', '/equipe', '/auditoria', '/conta'] as $p) {
            $this->get($p)->assertOk()->assertDontSee('<script>x', false)->assertDontSee('<b>prog', false);
        }
        $this->get('/baixar/..%2F.env')->assertNotFound();
        $this->get('/instalar.sh')->assertOk();
    }

    public function test_unidade_de_outro_cliente_e_recusada(): void
    {
        $a = $this->cliente('A');
        $u = $this->cliente('B')->unidades()->create(['nome' => 'Sede B']);
        $this->logado()->post("/clientes/{$a->id}/codigos", ['limite_usos' => 1, 'dias' => 1, 'unidade_id' => $u->id])->assertSessionHasErrors('unidade_id');
    }

    public function test_dispositivo_e_verificado_pela_maquina_certa(): void
    {
        $a = $this->cliente('A');
        $b = $this->cliente('B');
        $ta = $this->ativar($this->codigo($a))->json('token');
        $tb = $this->ativar($this->codigo($b))->json('token');
        $ma = $a->maquinas()->first();
        $this->logado()->post('/dispositivos', ['cliente_id' => $a->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1; rm', 'maquina_id' => $ma->id])->assertSessionHasErrors('ip');
        $this->post('/dispositivos', ['cliente_id' => $a->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'maquina_id' => $b->maquinas()->first()->id])->assertSessionHasErrors('maquina_id');
        $this->post('/dispositivos', ['cliente_id' => $a->id, 'nome' => 'RB', 'tipo' => 'mikrotik', 'ip' => '10.0.0.1', 'maquina_id' => $ma->id])->assertSessionHasNoErrors();
        $d = Dispositivo::sole();
        $this->assertSame('sem dados', $d->situacao());
        $this->enviar($ta)->assertJsonPath('alvos.0.ip', '10.0.0.1');
        $falha = ['verificacoes' => [['id' => $d->id, 'ok' => false]]];
        $this->enviar($tb, $falha)->assertOk()->assertJsonCount(0, 'alvos');
        $this->assertNull($d->fresh()->verificado_em);
        $this->enviar($ta, $falha);
        $this->enviar($ta, $falha);
        $this->assertSame(0, Incidente::count());
        $this->enviar($ta, $falha);
        $this->assertSame('critica', Incidente::sole()->severidade);
        $this->assertSame('offline', $d->fresh()->situacao());
        $this->logado('tecnico')->get('/')->assertOk()->assertSee('0,00%')->assertSee('MikroTik sem resposta');
        $this->get('/incidentes')->assertOk()->assertSee('RB');
        $this->enviar($ta, ['verificacoes' => [['id' => $d->id, 'ok' => true, 'ms' => 4]]]);
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        $this->travel(10)->minutes();
        $this->assertSame('sem dados', $d->fresh()->situacao());
        $this->delete("/dispositivos/{$d->id}")->assertRedirect();
        $this->assertSame(0, Dispositivo::count());
    }

    public function test_desinstalar_desvincula(): void
    {
        $t = $this->ativar($this->codigo($this->cliente()))->json('token');
        $this->withToken($t)->postJson('/api/v1/desativar')->assertOk();
        $this->assertSame('desvinculada', Maquina::first()->situacao());
        $this->enviar($t)->assertUnauthorized();
    }
}

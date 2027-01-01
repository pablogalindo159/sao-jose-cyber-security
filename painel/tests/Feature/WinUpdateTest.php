<?php

namespace Tests\Feature;

use App\Models\AtualizacaoWindows;
use App\Models\Cliente;
use App\Models\Incidente;
use App\Models\Manutencao;
use App\Models\Maquina;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WinUpdateTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['sj.credenciais_sem_https' => true]);
        $this->c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
    }

    private function maquina(string $n, string $tipo = 'estacao', string $so = 'windows'): Maquina
    {
        return Maquina::forceCreate(['uuid' => (string) str()->uuid(), 'cliente_id' => $this->c->id, 'identificador' => hash('sha256', $n), 'token_hash' => hash('sha256', str_pad($n, 64, 'x')), 'nome' => $n, 'tipo' => $tipo, 'sistema' => $so, 'versao_app' => '1.13.0', 'visto_em' => now(), 'avisar_offline' => $tipo === 'servidor',
            'inventario' => ['atualizacoes' => ['pendentes' => 6, 'seguranca' => 2, 'reiniciar' => false]]])->fresh();
    }

    private function contato(Maquina $m, ?array $w = null, string $v = '1.13.0')
    {
        $this->app['cache']->flush();

        return $this->withToken(str_pad($m->nome, 64, 'x'))->postJson('/api/v1/status', ['versao_app' => $v, 'nome' => $m->nome, 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]], 'win_update' => $w])->assertOk();
    }

    private function como(string $papel): void
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();
        $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    public function test_agenda_instala_reinicia_e_repete(): void
    {
        $m = $this->maquina('SRV', 'servidor');
        $l = $this->maquina('LIN', 'estacao', 'linux');
        $q = now()->addHours(3)->startOfMinute();
        $d = ['maquinas' => [$m->id, $l->id], 'que' => 'seguranca', 'hora' => 'marcada', 'quando' => $q->format('Y-m-d\TH:i'), 'reiniciar' => 1, 'semanal' => 1];
        $this->como('tecnico');
        $this->get('/atualizacoes')->assertOk()->assertDontSee('Agendar</button>', false);
        $this->post('/atualizacoes', $d)->assertForbidden();
        $this->como('admin');
        $this->post('/atualizacoes', ['quando' => '2020-01-01T00:00'] + $d)->assertSessionHasErrors('quando');
        $this->post('/atualizacoes', ['maquinas' => [$l->id]] + $d)->assertSessionHasErrors('maquinas');
        $this->post('/atualizacoes', $d)->assertSessionHasNoErrors();
        $a = AtualizacaoWindows::sole();
        $this->get('/atualizacoes')->assertOk()->assertSee('toda semana')->assertSee('6 pendentes, 2 de segurança');
        $this->contato($m)->assertJsonPath('win_update', null);
        $this->travelTo($q->copy()->addMinute());
        $this->contato($m, null, '1.12.0')->assertJsonPath('win_update', null);
        $this->contato($m)->assertJsonPath('win_update.id', $a->id)->assertJsonPath('win_update.reiniciar', true);
        $w = ['id' => $a->id, 'fase' => 'instalando', 'feitas' => 1, 'total' => 2, 'itens' => []];
        $this->contato($m, $w)->assertJsonPath('win_update.id', $a->id);
        $this->get('/atualizacoes')->assertSee('1 de 2');
        $it = [['titulo' => 'KB1', 'ok' => true], ['titulo' => 'KB2', 'ok' => true]];
        $this->contato($m, ['fase' => 'reiniciando', 'itens' => $it, 'falta' => true] + $w)->assertJsonPath('win_update.id', $a->id);
        // Sumir durante o reinício não gera alerta.
        $this->assertSame(1, Manutencao::valendo()->count());
        $this->travel(20)->minutes();
        $this->artisan('sj:verificar');
        $this->assertSame(0, Incidente::count());
        $this->contato($m, ['fase' => 'pronto', 'itens' => $it, 'falta' => false, 'reiniciou' => true] + $w)->assertJsonPath('win_update', null);
        $this->assertSame(0, Manutencao::valendo()->count());
        $this->assertSame('pronta', $a->fresh()->estado);
        $n = AtualizacaoWindows::where('estado', 'agendada')->sole();
        $this->assertTrue($n->quando->equalTo($q->copy()->addWeek()));
        $this->get('/atualizacoes')->assertSee('2 instalada(s) · reiniciou')->assertSee('KB2');
        $this->delete("/atualizacoes/{$n->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, AtualizacaoWindows::vivas()->count());
        $this->delete("/atualizacoes/{$n->id}")->assertStatus(422);
    }

    public function test_falha_pc_desligado_e_cancelamento(): void
    {
        $m = $this->maquina('PC');
        $this->como('admin');
        $nova = fn () => tap($this->post('/atualizacoes', ['maquinas' => [$m->id], 'que' => 'todas', 'hora' => 'agora', 'reiniciar' => 1])->assertSessionHasNoErrors(), fn () => null) ? AtualizacaoWindows::latest('id')->first() : null;
        $a = $nova();
        $this->contato($m, ['id' => $a->id, 'fase' => 'pronto', 'itens' => [['titulo' => 'KB', 'ok' => false, 'codigo' => '0x80070070']]])->assertJsonPath('win_update', null);
        $this->assertStringContainsString('1 falharam', Incidente::sole()->titulo);
        // Outra, sem falha: fecha o alerta.
        $a = $nova();
        $this->contato($m, ['id' => $a->id, 'fase' => 'pronto', 'itens' => []]);
        $this->assertNotNull(Incidente::sole()->resolvido_em);
        // Instalando: só deixa de reiniciar.
        $a = $nova();
        $this->contato($m, ['id' => $a->id, 'fase' => 'instalando']);
        $this->post('/atualizacoes', ['maquinas' => [$m->id], 'que' => 'todas', 'hora' => 'agora']);
        $this->assertSame(1, AtualizacaoWindows::vivas()->count());
        $this->delete("/atualizacoes/{$a->id}");
        $this->contato($m, ['id' => $a->id, 'fase' => 'instalando'])->assertJsonPath('win_update.reiniciar', false);
        $this->contato($m, ['id' => $a->id, 'fase' => 'pronto', 'falta' => true]);
        $this->assertStringContainsString('falta reiniciar', $a->fresh()->resumo());
        // Na contagem para reiniciar: cancelar tira o pedido, e o app aborta.
        $a = $nova();
        $this->contato($m, ['id' => $a->id, 'fase' => 'reiniciando', 'falta' => true]);
        $this->delete("/atualizacoes/{$a->id}");
        $this->contato($m, ['id' => $a->id, 'fase' => 'reiniciando', 'falta' => true])->assertJsonPath('win_update', null);
        $this->assertSame(0, Manutencao::valendo()->count());
        // Não voltou do reinício: avisa, mesmo sendo estação.
        $a = $nova();
        $this->contato($m, ['id' => $a->id, 'fase' => 'reiniciando', 'falta' => true]);
        $this->travel(46)->minutes();
        $this->artisan('sj:atualizacoes');
        $this->assertSame('alta', Incidente::where('tipo', 'winvolta')->sole()->severidade);
        $this->contato($m, ['id' => $a->id, 'fase' => 'pronto', 'reiniciou' => true]);
        $this->assertNotNull(Incidente::where('tipo', 'winvolta')->sole()->resolvido_em);
        // Ficou desligado a janela toda.
        $a = $nova();
        $this->travel(5)->hours();
        $this->contato($m)->assertJsonPath('win_update', null);
        $this->artisan('sj:atualizacoes');
        $this->assertSame('perdida', $a->fresh()->estado);
        $this->get('/atualizacoes')->assertOk()->assertSee('PC estava desligado');
    }
}

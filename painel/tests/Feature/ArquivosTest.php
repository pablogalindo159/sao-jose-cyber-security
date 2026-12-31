<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ArquivosTest extends TestCase
{
    use RefreshDatabase;

    private Maquina $m;

    private string $t;

    protected function setUp(): void
    {
        parent::setUp();
        $c = Cliente::create(['nome' => 'Cliente A', 'autorizado_em' => now(), 'ativo' => true]);
        $l = [];
        foreach (['a', 'b'] as $id) {
            $x = CodigoAtivacao::gerarTexto();
            CodigoAtivacao::create(['cliente_id' => $c->id, 'hash' => CodigoAtivacao::hashDe($x), 'final' => 'AAAA', 'limite_usos' => 1, 'expira_em' => now()->addDay()]);
            $l[$id] = $this->postJson('/api/v1/ativar', ['codigo' => $x, 'identificador' => str_repeat($id, 64), 'nome' => 'PC-'.$id, 'sistema' => 'windows', 'tipo' => 'servidor', 'versao_app' => '1.5.0'])->assertCreated();
        }
        $this->t = $l['a']->json('token');
        $this->m = Maquina::where('uuid', $l['a']->json('uuid'))->sole();
        Maquina::where('uuid', $l['b']->json('uuid'))->sole()->update(['apelido' => 'PC da Ana', 'inventario' => ['rede' => [['nome' => 'eth', 'ips' => ['192.168.0.31']]]]]);
        Ajuste::gravar(['wa_ativo' => '1', 'wa_severidade' => 'alta', 'wa_destinos' => '5541900000001']);
    }

    private function como(string $papel = 'admin'): static
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();

        return $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function api(string $rota, array $d)
    {
        $this->app['cache']->flush();

        return $this->withToken($this->t)->postJson('/api/v1/'.$rota, $d)->assertOk();
    }

    private function contato(array $x = [])
    {
        return $this->api('status', $x + ['versao_app' => '1.5.0', 'nome' => 'PC-a', 'cpu' => 1, 'memoria' => 1, 'ligada_ha' => 1, 'discos' => [['nome' => 'C:', 'total' => 1000, 'uso' => 10]]]);
    }

    private function item(string $arq, string $acao = 'apagado', int $atras = 60, string $u = 'EMPRESA\ana'): array
    {
        return ['em' => now()->timestamp - $atras, 'acao' => $acao, 'caminho' => 'D:\Dados\\'.$arq, 'usuario' => $u, 'ip' => '192.168.0.31', 'programa' => ''];
    }

    public function test_liga_recebe_e_mostra_quem_apagou(): void
    {
        $url = '/arquivos/'.$this->m->uuid;
        $this->contato()->assertJsonPath('arquivos', null);
        $this->api('arquivos', ['itens' => [$this->item('antes.txt')]]);
        $this->assertSame(0, DB::table('arquivos_acoes')->count());

        foreach (['\\\\SRV\\Dados', 'D:\\', 'C:\\Windows\\Temp', 'dados'] as $ruim) {
            $this->como()->post($url, ['pastas' => $ruim, 'limite' => 50])->assertSessionHasErrors('pastas');
        }
        $this->como()->post($url, ['pastas' => "D:\\Dados\\\r\nd:\\dados\r\nE:\\Projetos", 'limite' => 50])->assertSessionHasNoErrors();
        $this->contato(['arquivos' => ['ok' => true, 'pastas' => 2]])->assertJsonPath('arquivos.pastas', ['D:\Dados', 'E:\Projetos']);

        $l = [$this->item('Contratos\João_1.pdf'), $this->item('Preços.xlsx', 'alterado'), $this->item('velho.txt', 'movido', 60, 'EMPRESA\beto')];
        $this->api('arquivos', ['itens' => $l]);
        $this->api('arquivos', ['itens' => $l]); // reenvio não duplica
        $this->assertSame(3, DB::table('arquivos_acoes')->count());

        $this->como()->get($url)->assertOk()->assertSee('João_1.pdf')->assertSee('PC da Ana')->assertSee('EMPRESA\beto')->assertSee('Registrando');
        $this->como()->get($url.'?acao=apagado')->assertSee('João_1.pdf')->assertDontSee('velho.txt');
        $this->como()->get($url.'?'.http_build_query(['usuario' => 'EMPRESA\beto']))->assertSee('velho.txt')->assertDontSee('João_1.pdf');
        $this->como()->get($url.'?'.http_build_query(['texto' => 'contratos\\']))->assertSee('João_1.pdf')->assertDontSee('velho.txt');
        $this->como()->get($url.'?'.http_build_query(['texto' => '%']))->assertDontSee('João_1.pdf');
        $csv = $this->como()->get($url.'/csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('EMPRESA\ana;Apagou;D:\Dados\Contratos\João_1.pdf;"PC da Ana";192.168.0.31', $csv);
        $this->assertTrue(Auditoria::where('acao', 'Registro de arquivos consultado')->exists());
        $this->como()->get('/arquivos')->assertOk()->assertSee('E:\Projetos');
        foreach (['tecnico', 'visualizador'] as $p) {
            $this->como($p)->get($url)->assertForbidden();
            $this->como($p)->get('/')->assertDontSee('href="/arquivos"', false);
        }

        $this->como()->post($url, ['pastas' => '', 'limite' => 50]);
        $this->contato()->assertJsonPath('arquivos', null);
        $this->travel(91)->days();
        $this->artisan('sj:limpar');
        $this->assertSame(0, DB::table('arquivos_acoes')->count());
    }

    public function test_alerta_de_exclusao_em_massa(): void
    {
        $this->m->update(['pastas_registradas' => ['D:\Dados'], 'arquivos_limite' => 20]);
        $abertos = fn () => Incidente::where('tipo', 'like', 'arq:%')->get();
        // Espalhado no tempo, dividido entre pessoas ou só alterado: não alerta.
        $this->api('arquivos', ['itens' => array_map(fn ($i) => $this->item("lento$i", 'apagado', 40000 + $i * 60), range(1, 40))]);
        $this->api('arquivos', ['itens' => array_map(fn ($i) => $this->item("dois$i", 'apagado', 9000, 'EMPRESA\u'.($i % 2)), range(1, 38))]);
        $this->api('arquivos', ['itens' => array_map(fn ($i) => $this->item("alt$i", 'alterado', 90), range(1, 60))]);
        $this->assertCount(0, $abertos());
        // Metade em cada envio: soma.
        $this->api('arquivos', ['itens' => array_map(fn ($i) => $this->item("a$i", 'apagado', 200), range(1, 12))]);
        $this->assertCount(0, $abertos());
        $this->api('arquivos', ['itens' => array_map(fn ($i) => $this->item("b$i", 'movido', 100), range(1, 12))]);
        $this->assertCount(1, $abertos());
        $this->assertStringContainsString('EMPRESA\ana, 24 em 5 minutos (IP 192.168.0.31)', $abertos()[0]->titulo);
        $this->assertSame(1, Aviso::count());
        $this->api('arquivos', ['itens' => array_map(fn ($i) => $this->item("c$i", 'apagado', 30), range(1, 30))]);
        $this->assertSame(1, Aviso::count());
    }

    public function test_avisa_quando_o_registro_para(): void
    {
        $this->m->update(['pastas_registradas' => ['D:\Dados']]);
        $this->contato(['arquivos' => ['ok' => false, 'erro' => 'pasta não encontrada ou sem permissão: D:\Dados', 'pastas' => 1]]);
        $this->assertSame(1, Incidente::where('tipo', 'arqreg')->whereNull('resolvido_em')->count());
        $this->contato(['arquivos' => ['ok' => true, 'pastas' => 1]]);
        $this->assertSame(0, Incidente::where('tipo', 'arqreg')->whereNull('resolvido_em')->count());
    }
}

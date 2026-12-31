<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Aviso;
use App\Models\Backup;
use App\Models\Cliente;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\User;
use App\Services\Relatorio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupNuvemTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $c;

    private Maquina $srv;

    /** Computadores por empresa, no formato da documentação. */
    private array $disp = [];

    private int $status = 200;

    private ?string $motivo = 'IDrive® 360 service: disk not found';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->c = Cliente::create(['nome' => 'Padaria São João', 'autorizado_em' => now(), 'ativo' => true]);
        $this->srv = $this->maquina($this->c, 'SRV-01');
        $this->disp = [11 => [], 22 => [$this->d('a1', 22, 'srv-01')]];
        Ajuste::gravar(['idr_ativo' => '1', 'idr_chave' => 'chave-secreta', 'idr_desde' => now()->toIso8601String(), 'wa_ativo' => '1', 'wa_severidade' => 'alta', 'wa_destinos' => '5541900000001']);
        Http::preventStrayRequests();
        Http::fake(function ($q) {
            $this->assertSame('GET', $q->method());
            $this->assertSame('Bearer chave-secreta', $q->header('Authorization')[0]);
            if ($this->status !== 200) {
                return Http::response(['ok' => false, 'type' => 'x', 'message' => 'erro', 'code' => $this->status], $this->status);
            }
            parse_str((string) parse_url($q->url(), PHP_URL_QUERY), $p);

            return match (parse_url($q->url(), PHP_URL_PATH)) {
                '/api/msp/company' => Http::response(['name' => 'Informática São José', 'status' => 1, 'company_id' => 11, 'sub_company_list' => [['name' => 'PADARIA SAO JOAO', 'status' => 1, 'company_id' => 22]]]),
                '/api/msp/device/summary' => Http::response($this->disp[$p['company_id']] ?? []),
                '/api/msp/backup_plan' => Http::response([['id' => 'p1', 'name' => 'Diário', 'devices' => [['device_id' => 'a1', 'backup_status' => 'Failure', 'backup_failure_reason' => $this->motivo]]]]),
            };
        });
    }

    private function maquina(Cliente $c, string $nome, string $tipo = 'servidor'): Maquina
    {
        return Maquina::create(['cliente_id' => $c->id, 'uuid' => (string) Str::uuid(), 'identificador' => hash('sha256', $nome.$c->id), 'nome' => $nome, 'tipo' => $tipo, 'sistema' => 'windows', 'versao_app' => '1.5.0', 'visto_em' => now()]);
    }

    private function d(string $id, int $emp, string $nome, string $res = 'Success', ?string $ult = null): array
    {
        return ['name' => $nome, 'status' => 'online', 'device_id' => $id, 'company_id' => (string) $emp, 'custom_tag' => '', 'os' => 'windows', 'backup_status' => $res, 'version' => '1', 'group_name' => 'Default', 'last_backup' => $ult ?? now()->subHours(3)->format('Y-m-d\TH:i:s.000'), 'next_backup' => null, 'backup_sets' => ['CLOUD' => ['id' => 1, 'name' => 'x']], 'metadata' => []];
    }

    private function como(string $papel = 'admin'): static
    {
        $u = User::firstOrCreate(['email' => $papel.'@x.com'], ['name' => ucfirst($papel), 'password' => 'senha12345', 'papel' => $papel, 'ativo' => true]);
        $u->forceFill(['totp_segredo' => 'JBSWY3DPEHPK3PXP', 'totp_confirmado_em' => now()])->save();

        return $this->actingAs($u)->withSession(['2fa_ok' => $u->id]);
    }

    private function abertos(): array
    {
        return Incidente::whereNull('resolvido_em')->orderBy('id')->pluck('titulo')->all();
    }

    public function test_liga_pelo_nome_alerta_falha_e_normaliza(): void
    {
        $this->artisan('sj:backups')->assertSuccessful();
        $b = Backup::sole();
        $this->assertSame([$this->srv->id, $this->c->id, 'ok', 'PADARIA SAO JOAO'], [$b->maquina_id, $b->cliente_id, $b->resultado, $b->empresa]);
        $this->assertSame([], $this->abertos());
        $this->como()->get($this->srv->link())->assertOk()->assertSee('Backup em nuvem')->assertSee('Em dia');

        $this->travel(1)->days();
        $this->disp[22] = [$this->d('a1', 22, 'srv-01', 'Failed')];
        $this->artisan('sj:backups');
        $this->artisan('sj:backups');
        $this->assertSame(['Backup em nuvem falhou: backup service: disk not found'], $this->abertos());
        $this->assertSame(1, Aviso::count());
        // Tentando de novo: continua aberto. Deu certo: fecha.
        $this->disp[22][0]['backup_status'] = 'In Progress';
        $this->artisan('sj:backups');
        $this->assertCount(1, $this->abertos());
        $this->disp[22] = [$this->d('a1', 22, 'srv-01')];
        $this->artisan('sj:backups');
        $this->assertSame([], $this->abertos());

        $this->assertSame(3, DB::table('backup_execucoes')->count());
        $r = app(Relatorio::class)->dados($this->c, null, now()->startOfMonth(), now()->endOfDay());
        $this->assertSame(['SRV-01', 2, 1, 2], [$r['backups'][0]['nome'], $r['backups'][0]['com'], $r['backups'][0]['falhas'], $r['backups'][0]['dias']]);
        $html = view('relatorios.pdf', $r)->render();
        $this->assertStringContainsString('2 de 2', $html);
        $this->assertStringNotContainsStringIgnoringCase('idrive', $html);
    }

    public function test_backup_parado_e_incidente_resolvido_a_mao(): void
    {
        $this->artisan('sj:backups');
        $ult = $this->disp[22][0];
        $this->travel(1)->days();
        $this->artisan('sj:backups');
        $this->assertSame([], $this->abertos());
        $this->travel(2)->days();
        $this->artisan('sj:backups');
        $this->assertSame(['Backup em nuvem sem sucesso há 3 dia(s)'], $this->abertos());
        Incidente::whereNull('resolvido_em')->update(['resolvido_em' => now(), 'chave_aberta' => null, 'nota' => 'Vou ver']);
        $this->travel(2)->hours();
        $this->artisan('sj:backups');
        $this->assertSame([], $this->abertos());
        $this->travel(1)->days();
        $this->artisan('sj:backups');
        $this->assertCount(1, $this->abertos());
        // Não some do painel por engano quando a lista vem vazia.
        $this->disp[22] = [];
        $this->artisan('sj:backups')->assertFailed();
        $this->assertNull(Backup::sole()->sumiu_em);
        $this->disp[22] = [$ult];
    }

    public function test_servidor_sem_backup_e_duvida_no_nome(): void
    {
        $outro = $this->maquina($this->c, 'SRV-02');
        $pc = $this->maquina($this->c, 'CAIXA', 'estacao');
        $sem = $this->maquina(Cliente::create(['nome' => 'Não usa', 'autorizado_em' => now(), 'ativo' => true]), 'SRV-X');
        // Na empresa principal, nome repetido em dois clientes não é adivinhado.
        $this->maquina($sem->cliente, 'SRV-01');
        $this->disp[11] = [$this->d('b1', 11, 'SRV-01'), $this->d('b2', 11, 'SRV-X')];
        $this->travel(4)->days();
        $this->disp[22] = [$this->d('a1', 22, 'srv-01')];
        $this->disp[11] = [$this->d('b1', 11, 'SRV-01')];
        $this->artisan('sj:backups');
        $this->assertNull(Backup::where('externo', 'b1')->sole()->cliente_id);
        $this->assertSame(['Servidor sem backup em nuvem'], $this->abertos());
        $this->assertSame($outro->id, Incidente::sole()->maquina_id);
        $this->como()->get('/backup')->assertOk()->assertSee('Sem alerta')->assertSee('SRV-02')->assertSee('Não usa');

        $b = Backup::where('externo', 'b1')->sole();
        $this->como('visualizador')->put('/backup/'.$b->id, ['destino' => 'm:'.$outro->id])->assertForbidden();
        $this->como('tecnico')->put('/backup/'.$b->id, ['destino' => 'm:'.$outro->id])->assertRedirect();
        $this->assertSame([], $this->abertos());
        $this->artisan('sj:backups');
        $this->assertSame($outro->id, $b->fresh()->maquina_id);
        $this->como('tecnico')->put('/backup/'.$b->id, ['destino' => 'ignorar']);
        $this->assertCount(1, $this->abertos());
        $this->como('tecnico')->post('/backup/maquinas/'.$outro->uuid);
        $this->assertSame([], $this->abertos());
        $this->assertNotNull($pc);
    }

    public function test_chave_recusada_avisa_e_nao_vaza(): void
    {
        $this->artisan('sj:backups');
        $this->status = 401;
        $this->artisan('sj:backups')->assertFailed();
        $this->assertSame([], $this->abertos());
        $this->como()->get('/configuracoes')->assertOk()->assertSee('recusou a chave')->assertDontSee('chave-secreta');
        $this->travel(25)->hours();
        $this->artisan('sj:backups');
        $this->assertSame(['Consulta do backup em nuvem parada: O IDrive 360 recusou a chave da API.'], $this->abertos());
        $this->status = 200;
        $this->disp[22] = [$this->d('a1', 22, 'srv-01')];
        $this->artisan('sj:backups');
        $this->assertSame([], $this->abertos());
        $this->como()->post('/configuracoes/testar', ['o_que' => 'backup'])->assertSessionHas('ok', 'O IDrive 360 respondeu: 2 empresa(s), 0 computador(es) na primeira.');
        $this->como()->post('/configuracoes', ['grupo' => 'backup', 'idr_ativo' => '1', 'idr_chave' => ' Bearer nova ', 'idr_dias' => 3])->assertSessionHasNoErrors();
        $this->assertSame('nova', Ajuste::ler('idr_chave'));
        $this->como()->post('/configuracoes', ['grupo' => 'backup', 'idr_ativo' => '1', 'idr_chave' => '', 'idr_dias' => 3]);
        $this->assertSame('nova', Ajuste::ler('idr_chave'));
        $this->status = 429;
        $this->artisan('sj:backups')->assertFailed();
    }
}

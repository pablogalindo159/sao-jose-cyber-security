<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Backup;
use App\Models\Cliente;
use App\Models\Incidente;
use App\Models\Maquina;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Situação do backup pela API do IDrive 360. Só consulta: nunca altera nem apaga nada lá. */
class BackupNuvem
{
    private const API = 'https://api.idrive360.com/api/msp';

    /** Número da empresa => nome, da última consulta. */
    private array $nomes = [];

    public function __construct(private Avaliador $avaliador) {}

    public static function ligado(): bool
    {
        return Ajuste::ler('idr_ativo') === '1' && Ajuste::ler('idr_chave') !== '';
    }

    private function pedir(string $rota, array $q = []): array
    {
        if (Ajuste::ler('idr_chave') === '') {
            throw new \RuntimeException('Cadastre a chave da API.');
        }
        try {
            $r = Http::timeout(30)->acceptJson()->withToken(Ajuste::ler('idr_chave'))
                ->retry(3, app()->runningUnitTests() ? 0 : 5000, fn ($e) => $e instanceof ConnectionException || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())), false)
                ->get(self::API.$rota, $q);
        } catch (ConnectionException) {
            throw new \RuntimeException('Sem conexão com o IDrive 360.');
        }
        if ($r->status() === 401) {
            throw new \RuntimeException('O IDrive 360 recusou a chave da API.');
        }
        if (! $r->successful() || ! is_array($r->json())) {
            throw new \RuntimeException('IDrive 360 respondeu '.$r->status().': '.mb_substr((string) (is_array($r->json()) ? $r->json('message') : ''), 0, 150));
        }

        return $r->json();
    }

    /** A documentação não fixa o formato da lista: aceita lista, item único ou lista dentro de um campo. */
    private static function lista(array $r, string $id): array
    {
        if (isset($r[$id])) {
            return [$r];
        }
        if (! array_is_list($r)) {
            foreach ($r as $v) {
                if (is_array($v) && $v !== [] && array_is_list($v) && is_array($v[0]) && isset($v[0][$id])) {
                    return $v;
                }
            }
            if (collect($r)->contains(fn ($v) => $v === [])) {
                return [];
            }
            throw new \RuntimeException('O IDrive 360 respondeu num formato que o painel não conhece.');
        }

        return array_values(array_filter($r, fn ($x) => is_array($x) && isset($x[$id])));
    }

    /** A empresa da chave e todas as que estão dentro dela. */
    private function empresas(): array
    {
        $l = [];
        $anda = function (array $e) use (&$anda, &$l) {
            if (isset($e['company_id'])) {
                $l[(string) $e['company_id']] = (string) ($e['name'] ?? '');
            }
            foreach ($e['sub_company_list'] ?? [] as $s) {
                $anda($s);
            }
        };
        foreach (self::lista($this->pedir('/company'), 'company_id') as $e) {
            $anda($e);
        }

        return $l ?: throw new \RuntimeException('O IDrive 360 não devolveu nenhuma empresa.');
    }

    /** Usado no botão Testar. */
    public function testar(): string
    {
        $l = $this->empresas();
        $n = count(self::lista($this->pedir('/device/summary', ['company_id' => array_key_first($l)]), 'device_id'));

        return 'O IDrive 360 respondeu: '.count($l).' empresa(s), '.$n.' computador(es) na primeira.';
    }

    /** Devolve quantos computadores foram lidos. */
    public function sincronizar(): int
    {
        try {
            $n = $this->ler();
        } catch (\Throwable $e) {
            Ajuste::gravar(['idr_estado' => mb_substr($e->getMessage(), 0, 250)]);
            // Sem consulta há um dia, uma falha de backup passaria sem aviso.
            $base = Ajuste::ler('idr_em') ?: Ajuste::ler('idr_desde');
            if ($base && Carbon::parse($base)->lt(now()->subDay())) {
                $this->avaliador->abrirChave('idr:api', [], 'bkp_api', 'alta', 'Consulta do backup em nuvem parada: '.$e->getMessage(), 'monitoramento');
            }
            throw $e;
        }
        Ajuste::gravar(['idr_estado' => '', 'idr_em' => now()->toIso8601String()]);
        $this->avaliador->resolverChave('idr:api');
        $this->avaliar();

        return $n;
    }

    private function ler(): int
    {
        $itens = [];
        $this->nomes = $this->empresas();
        foreach (array_keys($this->nomes) as $id) {
            foreach (self::lista($this->pedir('/device/summary', ['company_id' => $id]), 'device_id') as $d) {
                // A empresa principal pode listar também os computadores das outras: vale a do próprio item.
                $itens[(string) $d['device_id']] = $d + ['company_id' => $id];
            }
        }
        if (! $itens && Backup::whereNull('sumiu_em')->exists()) {
            throw new \RuntimeException('O IDrive 360 devolveu a lista de computadores vazia.');
        }
        $motivos = $this->motivos(collect($itens)->filter(fn ($d) => self::resultado($d['backup_status'] ?? null) === 'falhou')->pluck('company_id')->unique()->all());
        DB::transaction(function () use ($itens, $motivos) {
            foreach ($itens as $id => $d) {
                $this->guardar((string) $id, $d, $motivos[$id] ?? null);
            }
            Backup::whereNull('sumiu_em')->whereNotIn('externo', array_map('strval', array_keys($itens)))->update(['sumiu_em' => now()]);
        });
        $this->vincular();

        return count($itens);
    }

    /** O resumo não diz por que falhou; o plano diz. Sem isso, o alerta sai sem o motivo. */
    private function motivos(array $empresas): array
    {
        $m = [];
        foreach ($empresas as $e) {
            try {
                foreach (self::lista($this->pedir('/backup_plan', ['company_id' => $e]), 'id') as $p) {
                    foreach ($p['devices'] ?? [] as $d) {
                        if (! empty($d['backup_failure_reason']) && isset($d['device_id'])) {
                            // O texto pode chegar ao cliente: sem o nome da ferramenta.
                            $m[(string) $d['device_id']] = trim(mb_substr(preg_replace('/\bIDrive(®|\s|360)*/iu', 'backup ', strip_tags((string) $d['backup_failure_reason'])), 0, 250));
                        }
                    }
                }
            } catch (\RuntimeException) {
                continue;
            }
        }

        return $m;
    }

    public static function resultado(?string $s): string
    {
        $s = strtolower(trim((string) $s));

        return match (true) {
            $s === '' => 'nunca',
            str_starts_with($s, 'succe') => 'ok',
            str_starts_with($s, 'fail') => 'falhou',
            str_contains($s, 'progress') => 'andamento',
            str_starts_with($s, 'cancel') => 'cancelado',
            default => 'outro',
        };
    }

    private static function data(mixed $v): ?CarbonInterface
    {
        // Vem sem fuso; o painel considera o daqui. Erro de horas não muda alerta contado em dias.
        return is_string($v) && $v !== '' ? rescue(fn () => Carbon::parse($v)->setTimezone(config('app.timezone'))->startOfSecond(), null, false) : null;
    }

    private function guardar(string $id, array $d, ?string $motivo): void
    {
        $b = Backup::firstOrNew(['externo' => $id]);
        $res = self::resultado($d['backup_status'] ?? null);
        $ult = self::data($d['last_backup'] ?? null);
        $ult = $ult?->isFuture() ? now()->startOfSecond() : $ult;
        $b->fill([
            'empresa_id' => (string) $d['company_id'], 'empresa' => mb_substr($this->nomes[(string) $d['company_id']] ?? '', 0, 200), 'nome' => mb_substr((string) ($d['name'] ?? $id), 0, 200),
            'situacao' => isset($d['status']) ? mb_substr(strtolower((string) $d['status']), 0, 20) : null, 'resultado' => $res, 'motivo' => $res === 'falhou' ? $motivo : null,
            'ultimo' => $ult, 'proximo' => self::data($d['next_backup'] ?? null), 'sumiu_em' => null,
        ]);
        if ($res === 'ok' && $ult) {
            $b->ultimo_ok = $ult;
        }
        $b->save();
        if ($ult && in_array($res, ['ok', 'falhou'], true)) {
            DB::table('backup_execucoes')->insertOrIgnore(['backup_id' => $b->id, 'em' => $ult, 'ok' => $res === 'ok']);
        }
    }

    private static function chave(string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($s)));
    }

    /** Liga pelo nome da empresa e do computador, só quando não há dúvida. */
    public function vincular(): void
    {
        $clientes = Cliente::where('ativo', true)->get(['id', 'nome'])->groupBy(fn ($c) => self::chave($c->nome));
        $maq = Maquina::emUso()->get(['id', 'cliente_id', 'nome', 'apelido']);
        foreach (Backup::whereNull('sumiu_em')->where('manual', false)->get() as $b) {
            $c = $clientes->get(self::chave((string) $b->empresa));
            $cliente = $c?->count() === 1 ? $c[0]->id : null;
            $n = self::chave($b->nome);
            $l = $n === '' ? collect() : $maq->filter(fn ($m) => (! $cliente || $m->cliente_id === $cliente) && in_array($n, [self::chave($m->nome), self::chave((string) $m->apelido)], true));
            $m = $l->count() === 1 ? $l->first() : null;
            $b->update(['maquina_id' => $m?->id, 'cliente_id' => $m?->cliente_id ?? $cliente]);
        }
    }

    /** Servidores em uso, sem backup conhecido e sem a marca de que não precisam. */
    public function descobertos(): Collection
    {
        return Maquina::emUso()->with('cliente', 'unidade')->where('tipo', 'servidor')->where('sem_backup', false)
            ->whereNotIn('id', Backup::valendo()->whereNotNull('maquina_id')->select('maquina_id'))->orderBy('cliente_id')->orderBy('nome')->get();
    }

    /** Abre e fecha os alertas conforme a situação de agora. */
    public function avaliar(): void
    {
        $abertos = [];
        foreach (Backup::valendo()->with('maquina', 'cliente')->whereNotNull('cliente_id')->get() as $b) {
            if (! $b->cliente->ativo || $b->maquina?->desvinculada_em) {
                continue;
            }
            $alvo = $b->maquina ?? $b->cliente;
            $quem = $b->maquina ? '' : " de {$b->nome}";
            $tipo = 'bkp:'.$b->id;
            $campo = $b->maquina ? ['maquina_id' => $alvo->id, 'cliente_id' => $b->cliente_id] : ['cliente_id' => $b->cliente_id];
            $titulo = match (true) {
                $b->resultado === 'falhou' => "Backup em nuvem$quem falhou".($b->motivo ? ": {$b->motivo}" : ''),
                $b->atrasado() => "Backup em nuvem$quem sem sucesso há ".(int) $b->semDesde()->diffInDays(now()).' dia(s)',
                default => null,
            };
            // Rodando de novo depois de falhar: ainda não resolveu.
            if ($titulo || $b->resultado === 'andamento') {
                $abertos[] = $tipo;
            }
            if ($titulo) {
                $this->abrir($tipo, $campo, $tipo, $b->maquina?->tipo === 'estacao' ? 'media' : 'alta', $titulo);
            }
        }
        // Só cobra servidor de quem já usa o backup: os outros clientes aparecem apenas na página.
        $usam = Backup::valendo()->whereNotNull('cliente_id')->distinct()->pluck('cliente_id')->all();
        foreach ($this->descobertos()->whereIn('cliente_id', $usam)->filter(fn ($m) => $m->created_at->lt(now()->subDays(3))) as $m) {
            $abertos[] = $k = 'bkps:'.$m->id;
            $this->abrir($k, ['maquina_id' => $m->id, 'cliente_id' => $m->cliente_id], 'bkp_sem', 'media', 'Servidor sem backup em nuvem');
        }
        Incidente::where(fn ($q) => $q->where('chave_aberta', 'like', 'bkp:%')->orWhere('chave_aberta', 'like', 'bkps:%'))->whereNotIn('chave_aberta', $abertos)->pluck('chave_aberta')
            ->each(fn ($k) => $this->avaliador->resolverChave($k));
    }

    private function abrir(string $chave, array $campo, string $tipo, string $sev, string $titulo): void
    {
        // Resolvido à mão há pouco: dá um dia para o próximo backup antes de cobrar de novo.
        if (! Incidente::where($campo)->where('tipo', $tipo)->where('resolvido_em', '>', now()->subDay())->where('nota', '!=', 'Normalizado automaticamente.')->exists()) {
            $this->avaliador->abrirChave($chave, $campo, $tipo, $sev, $titulo, 'monitoramento');
        }
    }

    /** Para o relatório do cliente. */
    public function periodo(Cliente $c, ?int $unidade, CarbonInterface $de, CarbonInterface $ate): Collection
    {
        $l = Backup::valendo()->with('maquina')->where('cliente_id', $c->id)->when($unidade, fn ($q) => $q->whereHas('maquina', fn ($m) => $m->where('unidade_id', $unidade)))->get();
        $ex = DB::table('backup_execucoes')->whereIn('backup_id', $l->pluck('id'))->whereBetween('em', [$de, $ate])->get()->groupBy('backup_id');

        return $l->map(function ($b) use ($ex, $de, $ate) {
            $e = $ex->get($b->id, collect());
            $ini = $b->created_at->copy()->startOfDay()->max($de);

            return ['nome' => $b->titulo(), 'com' => $e->where('ok', true)->map(fn ($x) => substr($x->em, 0, 10))->unique()->count(), 'falhas' => $e->where('ok', false)->count(),
                'dias' => $ini->gt($ate) ? 0 : (int) $ini->copy()->startOfDay()->diffInDays($ate->copy()->startOfDay()) + 1, 'ultimo' => $e->where('ok', true)->max('em')];
        })->filter(fn ($x) => $x['dias'] > 0)->sortBy('nome')->values();
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Maquina;
use App\Services\Avaliador;
use App\Services\BloqueioSites;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Quem apagou, alterou ou renomeou arquivos nas pastas escolhidas. */
class ArquivoController extends Controller
{
    public const VERSAO = '1.5.0';

    public const ACOES = ['apagado' => 'Apagou', 'alterado' => 'Criou ou alterou', 'movido' => 'Renomeou, moveu ou pôs na lixeira'];

    public function index(Escopo $e)
    {
        $l = $e->em(Maquina::emUso())->with('cliente', 'unidade')->where('sistema', 'windows')->orderBy('cliente_id')->orderByDesc('tipo')->orderBy('nome')->get();

        return view('arquivos.index', ['ligadas' => $l->filter(fn ($m) => $m->pastas_registradas), 'outras' => $l->reject(fn ($m) => $m->pastas_registradas)]);
    }

    public function show(Request $r, Maquina $maquina)
    {
        abort_unless($maquina->sistema === 'windows', 404);
        [$f, $q, $nomes] = $this->busca($r, $maquina);
        Auditoria::registrar('Registro de arquivos consultado', $maquina->cliente->nome.' / '.$maquina->titulo(), array_filter($f));

        return view('arquivos.show', [
            'm' => $maquina, 'f' => $f, 'nomes' => $nomes,
            'usuarios' => DB::table('arquivos_acoes')->where('maquina_id', $maquina->id)->distinct()->orderBy('usuario')->limit(300)->pluck('usuario'),
            'resumo' => (clone $q)->groupBy('usuario')->selectRaw("usuario, sum(case when acao = 'apagado' then 1 else 0 end) as apagado, sum(case when acao = 'movido' then 1 else 0 end) as movido, sum(case when acao = 'alterado' then 1 else 0 end) as alterado")->orderByDesc('apagado')->orderBy('usuario')->limit(20)->get(),
            'itens' => $q->orderByDesc('em')->orderByDesc('id')->paginate(100)->withQueryString(),
        ]);
    }

    public function csv(Request $r, Maquina $maquina)
    {
        [$f, $q, $nomes] = $this->busca($r, $maquina);
        Auditoria::registrar('Registro de arquivos exportado', $maquina->cliente->nome.' / '.$maquina->titulo(), array_filter($f));

        return response()->streamDownload(function () use ($q, $nomes) {
            // Planilhas executam textos iniciados por = + - @; o apóstrofo impede.
            $s = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
            $o = fopen('php://output', 'w');
            fwrite($o, "\xEF\xBB\xBF");
            fputcsv($o, ['Quando', 'Usuário', 'O que fez', 'Arquivo', 'Computador', 'IP', 'Programa'], ';', '"', '');
            foreach ($q->orderByDesc('em')->orderByDesc('id')->limit(100000)->cursor() as $x) {
                fputcsv($o, array_map($s, [Carbon::parse($x->em)->format('d/m/Y H:i:s'), $x->usuario, self::ACOES[$x->acao], $x->caminho, $nomes[$x->ip] ?? '', $x->ip, $x->programa]), ';', '"', '');
            }
        }, 'arquivos-'.$f['de'].'-a-'.$f['ate'].'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    private function busca(Request $r, Maquina $m): array
    {
        $f = $r->validate(['de' => 'nullable|date_format:Y-m-d', 'ate' => 'nullable|date_format:Y-m-d', 'usuario' => 'nullable|string|max:120', 'acao' => ['nullable', Rule::in(array_keys(self::ACOES))], 'texto' => 'nullable|string|max:200'])
            + ['de' => null, 'ate' => null, 'usuario' => null, 'acao' => null, 'texto' => null];
        $f['ate'] ??= now()->format('Y-m-d');
        $f['de'] ??= Carbon::parse($f['ate'])->subDays(6)->format('Y-m-d');
        $q = DB::table('arquivos_acoes')->where('maquina_id', $m->id)->whereBetween('em', [Carbon::parse($f['de'])->startOfDay(), Carbon::parse($f['ate'])->endOfDay()])
            ->when($f['usuario'], fn ($q, $u) => $q->where('usuario', $u))->when($f['acao'], fn ($q, $a) => $q->where('acao', $a))
            // Barra invertida e os curingas do LIKE são texto comum num caminho.
            ->when($f['texto'], fn ($q, $t) => $q->whereRaw("lower(caminho) like ? escape '!'", ['%'.mb_strtolower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $t)).'%']));

        return [$f, $q, app(BloqueioSites::class)->nomesDaRede($m->cliente_id, $m->unidade_id)];
    }

    public function salvar(Request $r, Maquina $maquina)
    {
        abort_unless($maquina->sistema === 'windows' && ! $maquina->desvinculada_em, 422);
        $d = $r->validate(['pastas' => 'nullable|string|max:5000', 'limite' => 'required|integer|between:5,100000']);
        $l = collect(preg_split('/\R/', (string) ($d['pastas'] ?? '')))->map(fn ($s) => rtrim(trim($s), '/\\'))->filter()->unique(fn ($s) => mb_strtolower($s))->values();
        if ($ruim = $l->first(fn ($s) => ! preg_match('#^[a-zA-Z]:\\\\[^<>"|?*/]+$#', $s))) {
            return back()->withInput()->withErrors(['pastas' => "\"$ruim\" não serve. Use o caminho no próprio servidor, como D:\\Dados, e não \\\\SERVIDOR\\Dados nem um disco inteiro."]);
        }
        if ($ruim = $l->first(fn ($s) => preg_match('#^[a-z]:\\\\(windows|program files|program files \(x86\)|programdata)(\\\\|$)#i', $s))) {
            return back()->withInput()->withErrors(['pastas' => "\"$ruim\" é pasta do sistema e geraria registros demais."]);
        }
        $maquina->update(['pastas_registradas' => $l->isEmpty() ? null : $l->take(20)->all(), 'arquivos_limite' => $d['limite']] + ($l->isEmpty() ? ['arquivos_estado' => null] : []));
        Auditoria::registrar($l->isEmpty() ? 'Registro de arquivos desligado' : 'Registro de arquivos ligado', $maquina->cliente->nome.' / '.$maquina->titulo(), ['pastas' => $l->all(), 'limite' => $d['limite']]);

        return redirect("/arquivos/{$maquina->uuid}")->with('ok', $l->isEmpty() ? 'Registro desligado. O que já foi guardado continua até vencer o prazo.' : 'Salvo. O app aplica em alguns minutos.');
    }

    /** Chegada dos registros do app. */
    public function receber(Request $r, Avaliador $a)
    {
        $d = $r->validate([
            'itens' => 'required|array|max:1000', 'itens.*.em' => 'required|integer|min:1', 'itens.*.acao' => ['required', Rule::in(array_keys(self::ACOES))],
            'itens.*.caminho' => 'required|string|max:500', 'itens.*.usuario' => 'required|string|max:120', 'itens.*.ip' => 'nullable|ip', 'itens.*.programa' => 'nullable|string|max:80',
        ]);
        /** @var Maquina $m */
        $m = $r->attributes->get('maquina');
        if (! $m->pastas_registradas) {
            return response()->json(['message' => 'Registro desligado.']);
        }
        $l = [];
        $minimo = now()->subDays(config('sj.dias_arquivos'))->timestamp;
        foreach ($d['itens'] as $i) {
            if ($i['em'] < $minimo) {
                continue;
            }
            // Relógio adiantado no cliente não pode criar registro no futuro.
            $l[] = ['maquina_id' => $m->id, 'em' => now()->setTimestamp(min($i['em'], now()->timestamp)), 'acao' => $i['acao'], 'caminho' => $i['caminho'], 'usuario' => $i['usuario'], 'ip' => $i['ip'] ?? null, 'programa' => ($i['programa'] ?? '') ?: null,
                'marca' => sha1(implode('|', [$i['em'], $i['acao'], $i['caminho'], $i['usuario']]))];
        }
        foreach (array_chunk($l, 200) as $p) {
            DB::table('arquivos_acoes')->insertOrIgnore($p);
        }
        $this->emMassa($m, $l, $a);

        return response()->json(['message' => 'Recebido.']);
    }

    /** Muitos arquivos sumindo em 5 minutos pelo mesmo usuário. */
    private function emMassa(Maquina $m, array $l, Avaliador $a): void
    {
        $sumiu = collect($l)->whereIn('acao', ['apagado', 'movido'])->filter(fn ($x) => $x['em']->gt(now()->subDay()));
        foreach ($sumiu->groupBy('usuario') as $u => $g) {
            $em = DB::table('arquivos_acoes')->where('maquina_id', $m->id)->where('usuario', $u)->whereIn('acao', ['apagado', 'movido'])
                ->whereBetween('em', [$g->min('em')->copy()->subMinutes(5), $g->max('em')->copy()->addMinutes(5)])->orderBy('em')->pluck('em')->map(fn ($x) => strtotime($x))->all();
            $maior = $ini = 0;
            foreach ($em as $k => $t) {
                while ($em[$ini] < $t - 300) {
                    $ini++;
                }
                $maior = max($maior, $k - $ini + 1);
            }
            if ($maior >= $m->arquivos_limite) {
                $ip = $g->pluck('ip')->filter()->last();
                $a->abrir($m, 'arq:'.substr(sha1((string) $u), 0, 10), 'alta', "Muitos arquivos apagados ou movidos: $u, $maior em 5 minutos".($ip ? " (IP $ip)" : ''), 'seguranca');
            }
        }
    }
}

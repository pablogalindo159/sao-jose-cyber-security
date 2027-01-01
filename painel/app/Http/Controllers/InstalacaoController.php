<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Maquina;
use App\Services\Versoes;
use Illuminate\Http\Request;

class InstalacaoController extends Controller
{
    private const ARQUIVOS = ['SJCyberSetup.exe', 'sjcyber.exe', 'sjcyber-linux-amd64', 'sjcyber-linux-arm64'];

    public function index()
    {
        $v = Versoes::nova();
        $q = fn () => Maquina::emUso();

        return view('instalacao', ['nova' => $v, 'feitas' => $v ? $q()->where('versao_app', $v)->count() : 0, 'faltam' => $v ? $q()->where('versao_app', '!=', $v)->count() : 0, 'pilotos' => $q()->where('piloto', true)->count(),
            'recusaram' => $v ? $q()->where('recusou_versao', $v)->with('cliente')->get() : collect(), 'estado' => ! $v || Ajuste::ler('upd_versao') !== $v ? 'aguardando' : (Ajuste::ler('upd_pausada') === $v ? 'parada' : (Ajuste::ler('upd_liberada') === $v ? 'liberada' : 'teste')),
            'temWindows' => is_file(base_path('instaladores/SJCyberSetup.exe'))]);
    }

    public function versao(Request $r)
    {
        $d = $r->validate(['acao' => 'required|in:liberar,parar,tentar', 'maquina_id' => 'required_if:acao,tentar|nullable|exists:maquinas,id']);
        abort_unless($v = Versoes::nova(), 404);
        Ajuste::gravar((Ajuste::ler('upd_versao') !== $v ? ['upd_versao' => $v, 'upd_vista_em' => now()->toIso8601String()] : []) + match ($d['acao']) {
            'liberar' => ['upd_liberada' => $v, 'upd_pausada' => ''],
            'parar' => ['upd_liberada' => '', 'upd_pausada' => $v],
            'tentar' => ['upd_forcar' => $v.':'.$d['maquina_id']],
        });
        Auditoria::registrar(['liberar' => 'Versão do app liberada', 'parar' => 'Versão do app parada', 'tentar' => 'Nova tentativa de atualizar o app'][$d['acao']], $v, $d['acao'] === 'tentar' ? ['maquina' => Maquina::find($d['maquina_id'])->titulo()] : []);

        return back()->with('ok', ['liberar' => 'Liberada. Cada computador atualiza no próximo contato.', 'parar' => 'Parada. Quem já atualizou continua na versão nova.', 'tentar' => 'O computador tenta de novo no próximo contato.'][$d['acao']]);
    }

    public function baixar(string $arquivo)
    {
        abort_unless(in_array($arquivo, self::ARQUIVOS, true) && is_file($c = base_path("instaladores/$arquivo")), 404);

        return response()->download($c);
    }

    public function script()
    {
        return response(str_replace('__SERVIDOR__', rtrim(config('app.url'), '/'), file_get_contents(base_path('instaladores/instalar.sh'))))
            ->header('Content-Type', 'text/plain; charset=utf-8');
    }
}

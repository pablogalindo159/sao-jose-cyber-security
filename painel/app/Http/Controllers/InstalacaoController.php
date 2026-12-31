<?php

namespace App\Http\Controllers;

class InstalacaoController extends Controller
{
    private const ARQUIVOS = ['SJCyberSetup.exe', 'sjcyber.exe', 'sjcyber-linux-amd64', 'sjcyber-linux-arm64'];

    public function index()
    {
        return view('instalacao', ['temWindows' => is_file(base_path('instaladores/SJCyberSetup.exe'))]);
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

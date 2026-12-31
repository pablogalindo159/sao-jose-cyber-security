<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Plantao;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class EquipeController extends Controller
{
    public function index()
    {
        return view('equipe.index', ['usuarios' => User::orderByDesc('ativo')->orderBy('name')->get(), 'plantoes' => Plantao::with('user')->where('fim', '>', now())->orderBy('inicio')->get()]);
    }

    public function criar(Request $r)
    {
        $d = $r->validate([
            'name' => 'required|string|max:100', 'email' => 'required|email|max:150|unique:users',
            'papel' => ['required', Rule::in(array_keys(User::PAPEIS))], 'password' => ['required', Password::defaults()],
        ]);
        User::create($d + ['trocar_senha' => true]);
        Auditoria::registrar('Usuário criado', $d['email'], ['papel' => $d['papel']]);

        return back()->with('ok', 'Usuário criado. Ele troca a senha e configura o 2FA no primeiro acesso.');
    }

    public function salvar(Request $r, User $user)
    {
        $d = $r->validate(['papel' => ['required', Rule::in(array_keys(User::PAPEIS))], 'whatsapp' => 'nullable|digits_between:10,15']);
        if ($user->is($r->user())) {
            // O próprio número pode; o próprio acesso, não.
            if ($d['papel'] === $user->papel) {
                $user->update(['whatsapp' => $d['whatsapp'] ?? null]);

                return back()->with('ok', 'Número salvo.');
            }

            return back()->withErrors(['papel' => 'Peça a outro administrador para alterar o seu próprio acesso.']);
        }
        $user->update($d + ['ativo' => $r->boolean('ativo')]);
        if ($user->wasChanged(['papel', 'ativo'])) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Auditoria::registrar('Usuário alterado', $user->email, ['papel' => $user->papel, 'ativo' => $user->ativo]);

        return back()->with('ok', 'Acesso atualizado.');
    }

    public function plantao(Request $r)
    {
        $d = $r->validate(['user_id' => ['required', Rule::exists('users', 'id')->where('ativo', true)], 'inicio' => 'required|date', 'fim' => 'required|date|after:inicio']);
        Plantao::create($d);
        Auditoria::registrar('Plantão criado', User::find($d['user_id'])->name, ['inicio' => $d['inicio'], 'fim' => $d['fim']]);

        return back()->with('ok', 'Plantão salvo.');
    }

    public function removerPlantao(Plantao $plantao)
    {
        Auditoria::registrar('Plantão removido', $plantao->user->name);
        $plantao->delete();

        return back()->with('ok', 'Plantão removido.');
    }

    public function conta()
    {
        return view('equipe.conta');
    }

    public function trocarSenha(Request $r)
    {
        $d = $r->validate([
            'senha_atual' => 'required|current_password',
            'password' => ['required', 'confirmed', 'different:senha_atual', Password::defaults()],
        ]);
        $r->user()->update(['password' => $d['password'], 'trocar_senha' => false]);
        DB::table('sessions')->where('user_id', $r->user()->id)->where('id', '!=', $r->session()->getId())->delete();
        Auditoria::registrar('Senha trocada', $r->user()->email);

        return redirect('/')->with('ok', 'Senha trocada.');
    }

    public function auditoria()
    {
        return view('equipe.auditoria', ['registros' => Auditoria::latest('id')->paginate(50)]);
    }
}

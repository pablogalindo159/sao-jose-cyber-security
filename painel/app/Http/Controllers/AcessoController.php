<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AcessoController extends Controller
{
    public function formulario()
    {
        return view('acesso.entrar');
    }

    public function entrar(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:150', 'password' => 'required|string|max:200']);
        $chave = 'login:'.strtolower($d['email']).'|'.$r->ip();
        $this->limitar($chave, 'email');

        if (! Auth::attempt(['email' => $d['email'], 'password' => $d['password'], 'ativo' => true])) {
            RateLimiter::hit($chave, 300);
            Auditoria::registrar('Falha de login', $d['email'], [], 'Visitante');
            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos.']);
        }
        RateLimiter::clear($chave);
        $r->session()->regenerate();

        return redirect('/');
    }

    public function sair(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/entrar');
    }

    public function configurar(Request $r, Google2FA $g)
    {
        $u = $r->user();
        if ($u->totp_confirmado_em) {
            return redirect('/2fa');
        }
        if (! $u->totp_segredo) {
            $u->forceFill(['totp_segredo' => $g->generateSecretKey(32)])->save();
        }
        $url = $g->getQRCodeUrl(config('sj.nome'), $u->email, $u->totp_segredo);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($url);

        return view('acesso.configurar', ['qr' => 'data:image/svg+xml;base64,'.base64_encode($svg), 'segredo' => $u->totp_segredo]);
    }

    public function confirmar(Request $r, Google2FA $g)
    {
        $u = $r->user();
        abort_if($u->totp_confirmado_em || ! $u->totp_segredo, 403);
        $this->validarTotp($r, $u, $g);

        $codigos = array_map(fn () => implode('-', str_split(bin2hex(random_bytes(5)), 5)), range(1, 8));
        $u->forceFill([
            'totp_confirmado_em' => now(),
            'codigos_recuperacao' => array_map(fn ($c) => hash('sha256', $c), $codigos),
        ])->save();
        $this->liberar($r, $u);
        Auditoria::registrar('2FA configurado', $u->email);

        return view('acesso.recuperacao', ['codigos' => $codigos]);
    }

    public function desafio(Request $r)
    {
        if (! $r->user()->totp_confirmado_em) {
            return redirect('/2fa/configurar');
        }

        return $r->session()->get('2fa_ok') === $r->user()->id ? redirect('/') : view('acesso.desafio');
    }

    public function conferir(Request $r, Google2FA $g)
    {
        $u = $r->user();
        abort_unless($u->totp_confirmado_em && $u->ativo, 403);
        $cod = strtolower(trim((string) $r->input('codigo')));

        if (preg_match('/^[a-f0-9]{5}-[a-f0-9]{5}$/', $cod)) {
            $this->limitar('2fa:'.$u->id, 'codigo');
            $ok = DB::transaction(function () use ($u, $cod) {
                $x = User::lockForUpdate()->find($u->id);
                $resta = array_values(array_diff($x->codigos_recuperacao ?? [], [hash('sha256', $cod)]));
                if (count($resta) === count($x->codigos_recuperacao ?? [])) {
                    return false;
                }

                return $x->forceFill(['codigos_recuperacao' => $resta])->save();
            });
            if (! $ok) {
                RateLimiter::hit('2fa:'.$u->id, 300);
                throw ValidationException::withMessages(['codigo' => 'Código incorreto.']);
            }
            Auditoria::registrar('Código de recuperação usado', $u->email);
        } else {
            $this->validarTotp($r, $u, $g);
        }
        $this->liberar($r, $u);
        Auditoria::registrar('Login', $u->email);

        return redirect('/');
    }

    private function validarTotp(Request $r, User $u, Google2FA $g): void
    {
        $chave = '2fa:'.$u->id;
        $this->limitar($chave, 'codigo');
        $cod = preg_replace('/\D/', '', (string) $r->input('codigo'));
        $passo = strlen($cod) === 6 ? $g->verifyKeyNewer($u->totp_segredo, $cod, $u->totp_ultimo_passo ?? 0) : false;
        // Gravação condicional: o mesmo código não vale duas vezes, nem em acessos simultâneos.
        $ok = $passo !== false && User::whereKey($u->id)
            ->where(fn ($q) => $q->whereNull('totp_ultimo_passo')->orWhere('totp_ultimo_passo', '<', $passo))
            ->update(['totp_ultimo_passo' => $passo]) === 1;
        if (! $ok) {
            RateLimiter::hit($chave, 300);
            throw ValidationException::withMessages(['codigo' => 'Código incorreto ou já usado. Aguarde o próximo e tente de novo.']);
        }
        $u->refresh();
    }

    private function liberar(Request $r, User $u): void
    {
        RateLimiter::clear('2fa:'.$u->id);
        $r->session()->regenerate();
        $r->session()->put('2fa_ok', $u->id);
    }

    private function limitar(string $chave, string $campo): void
    {
        if (RateLimiter::tooManyAttempts($chave, 5)) {
            throw ValidationException::withMessages([$campo => 'Muitas tentativas. Aguarde '.ceil(RateLimiter::availableIn($chave) / 60).' min.']);
        }
    }
}

<?php

namespace App\Services;

use App\Models\Dominio;
use App\Models\Endereco;
use App\Models\Incidente;
use Illuminate\Database\Eloquent\Builder;

/** Olha os clientes como quem está na internet: portas abertas, sites, domínios e e-mail. */
class Externo
{
    public function __construct(private Sonda $s, private Avaliador $a) {}

    public static function ativos(Builder $q): Builder
    {
        return $q->whereHas('cliente', fn ($c) => $c->where('ativo', true)->whereNotNull('autorizado_em'));
    }

    // ---------- Portas ----------

    public function portas(Endereco $e): void
    {
        $x = $e->endereco;
        if ($e->maquina_id) {
            // IP antigo pode já ser de outra pessoa: só vale o que o computador usa agora.
            $x = $e->maquina?->visto_em?->gt(now()->subMinutes(10)) ? $e->maquina->ip_publico : null;
            if (! $x) {
                $e->update(['erro' => 'O computador que informa o IP está sem contato.']);

                return;
            }
        }
        if (! $ip = $this->s->ip((string) $x)) {
            $e->update(['erro' => 'Endereço não encontrado ou não é público.']);

            return;
        }
        $todas = array_keys(config('externo.portas'));
        $abertas = $this->s->portas($ip, $todas);
        // Uma porta que sumiu é conferida de novo antes de dar como fechada.
        if ($sumiu = array_diff($e->dados['abertas'] ?? [], $abertas)) {
            $abertas = array_merge($abertas, $this->s->portas($ip, $sumiu, 6));
            sort($abertas);
        }
        if (count($abertas) > count($todas) * 0.8) {
            $e->update(['erro' => 'Quase todas as portas respondem: há uma proteção no caminho e o teste não serve.', 'testado_em' => now()]);

            return;
        }
        $e->update(['dados' => ['ip' => $ip, 'abertas' => array_values($abertas)], 'erro' => null, 'testado_em' => now()]);
        $this->avisarPortas($e);
    }

    public function avisarPortas(Endereco $e): void
    {
        $expostas = $e->expostas();
        foreach (config('externo.portas') as $p => [$sev, $oque]) {
            $k = "px:{$e->id}:$p";
            in_array($p, $expostas, true)
                ? $this->a->abrir($e->cliente, $k, $sev, "Porta $p aberta para a internet em {$e->nome}: $oque", 'seguranca')
                : $this->a->resolver($e->cliente, $k);
        }
    }

    // ---------- Sites ----------

    public function sites(): int
    {
        $l = self::ativos(Dominio::with('cliente')->whereNotNull('site'))->get();
        $r = $l->mapWithKeys(fn ($d) => [$d->id => $this->s->site($d->site)]);
        if ($r->contains(fn ($x) => ! $x['ok']) && ! $this->s->temInternet()) {
            return 0;
        }
        foreach ($l as $d) {
            $this->avisarSite($d, $r[$d->id]);
        }

        return $l->count();
    }

    public function avisarSite(Dominio $d, array $x): void
    {
        $d->update(['falhas' => $x['ok'] ? 0 : min($d->falhas + 1, 100), 'site_em' => now(), 'dados' => ['site' => $x] + ($d->dados ?? [])]);
        if ($x['ok']) {
            $this->a->resolver($d->cliente, "site:{$d->id}");
        } elseif ($d->falhas >= 2) {
            $this->a->abrir($d->cliente, "site:{$d->id}", 'alta', "Site {$d->site} fora do ar: {$x['erro']}");
        }
    }

    // ---------- Certificado, domínio e e-mail ----------

    public function dominio(Dominio $d): void
    {
        $n = $d->dados ?? [];
        if ($d->site && ($v = $this->s->certificado($d->site))) {
            $n['certificado'] = $v;
        }
        // Registro fora do ar não apaga o que já se sabia.
        if ($v = $this->s->vencimento($d->dominio)) {
            $n['vence'] = $v;
        }
        if ($d->email) {
            $n['email'] = $this->email($d->dominio, $d->seletor) ?? ($n['email'] ?? null);
        }
        $d->update(['dados' => $n, 'testado_em' => now()]);
        $this->prazo($d, "ssl:{$d->id}", $d->site ? ($n['certificado'] ?? null) : null, 15, 3, "Certificado do site {$d->site}");
        $this->prazo($d, "dom:{$d->id}", $n['vence'] ?? null, 30, 7, "Domínio {$d->dominio}");
        $e = $d->email ? ($n['email'] ?? null) : null;
        $e && $e['risco']
            ? $this->a->abrir($d->cliente, "mail:{$d->id}", 'media', "E-mail de {$d->dominio} pode ser falsificado: {$e['risco']}", 'seguranca')
            : $this->a->resolver($d->cliente, "mail:{$d->id}");
    }

    private function prazo(Dominio $d, string $k, ?string $data, int $aviso, int $urgente, string $nome): void
    {
        $dias = Dominio::dias($data);
        if ($dias === null || $dias > $aviso) {
            $this->a->resolver($d->cliente, $k);

            return;
        }
        $this->a->abrir($d->cliente, $k, $dias <= $urgente ? 'critica' : 'alta', $nome.($dias < 0 ? ' venceu' : " vence em $dias dia(s)"));
    }

    /**
     * Cada item: [situação, explicação, o que fazer]. Nulo quando o DNS não respondeu.
     *
     * @return array<string, mixed>|null
     */
    public function email(string $dominio, ?string $seletor): ?array
    {
        $txt = $this->s->txt($dominio);
        $dm = $this->s->txt("_dmarc.$dominio");
        $mx = $this->s->dns($dominio, DNS_MX);
        if ($txt === null || $dm === null || $mx === null) {
            return null;
        }
        $recebe = (bool) array_filter($mx, fn ($m) => ($m['target'] ?? '') !== '' && $m['target'] !== '.');
        $spf = array_values(array_filter($txt, fn ($t) => preg_match('/^v=spf1(\s|$)/i', $t)));
        $r = ['recebe' => $recebe];
        $r['spf'] = match (true) {
            ! $spf => ['ruim', 'Não existe', $recebe ? 'Criar com o valor indicado pelo serviço de e-mail do cliente.' : 'O domínio não recebe e-mail. Criar um TXT com: v=spf1 -all'],
            count($spf) > 1 => ['ruim', 'Há mais de um, e por isso nenhum vale', 'Juntar tudo em um só registro.'],
            (bool) preg_match('/\s\+?all\b/i', $spf[0]) => ['ruim', 'Permite que qualquer servidor envie', 'Trocar o final por ~all ou -all.'],
            (bool) preg_match('/\s[~-]all\b/i', $spf[0]), (bool) preg_match('/\sredirect=/i', $spf[0]) => ['ok', 'Certo', null],
            default => ['fraco', 'Existe, mas não recusa ninguém', 'Terminar o registro com ~all ou -all.'],
        };
        $dmarc = array_values(array_filter($dm, fn ($t) => preg_match('/^v=DMARC1\s*;/i', $t)));
        $p = $dmarc && preg_match('/;\s*p\s*=\s*(\w+)/i', $dmarc[0], $m) ? strtolower($m[1]) : null;
        $r['dmarc'] = match (true) {
            ! $dmarc => ['ruim', 'Não existe', "Criar um TXT em _dmarc.$dominio com: v=DMARC1; p=none; rua=mailto:E-MAIL-PARA-RELATORIOS. Depois de conferir os relatórios, trocar p=none por p=quarantine."],
            count($dmarc) > 1 => ['ruim', 'Há mais de um, e por isso nenhum vale', 'Deixar um só registro.'],
            in_array($p, ['quarantine', 'reject'], true) => ['ok', $p === 'reject' ? 'Certo: recusa e-mail falso' : 'Certo: manda e-mail falso para o spam', null],
            default => ['fraco', 'Só observa: o e-mail falso ainda chega', 'Conferir os relatórios e trocar p=none por p=quarantine.'],
        };
        $achou = null;
        foreach ($seletor ? [$seletor] : config('externo.seletores') as $s) {
            if (array_filter($this->s->txt("$s._domainkey.$dominio") ?? [], fn ($t) => preg_match('/(^|;)\s*p=[A-Za-z0-9+\/]/', $t))) {
                $achou = $s;
                break;
            }
        }
        $r['dkim'] = $achou ? ['ok', "Certo (seletor $achou)", null]
            : ($recebe ? ['fraco', $seletor ? "Não achei no seletor $seletor" : 'Não achei nos nomes mais comuns', $seletor ? 'Conferir o seletor e ligar a assinatura DKIM no serviço de e-mail.' : 'Se já estiver ligado, informe o seletor aqui. Se não, ligar no serviço de e-mail.'] : ['ok', 'Não precisa: o domínio não recebe e-mail', null]);
        $falta = array_keys(array_filter(['SPF' => $r['spf'][0] === 'ruim', 'DMARC' => $r['dmarc'][0] === 'ruim']));
        $r['risco'] = $falta ? 'falta acertar '.implode(' e ', $falta) : null;

        return $r;
    }

    /** O item saiu da lista: os alertas dele saem junto. */
    public function esquecer(Endereco|Dominio $x): void
    {
        $k = $x instanceof Endereco ? ["px:{$x->id}:"] : ["site:{$x->id}", "ssl:{$x->id}", "dom:{$x->id}", "mail:{$x->id}"];
        foreach (Incidente::where('cliente_id', $x->cliente_id)->whereNull('resolvido_em')->whereNotNull('chave_aberta')->get() as $i) {
            foreach ($k as $c) {
                if ($i->tipo === $c || (str_ends_with($c, ':') && str_starts_with($i->tipo, $c))) {
                    $this->a->resolver($x->cliente, $i->tipo);
                }
            }
        }
    }
}

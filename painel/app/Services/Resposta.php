<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Comando;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\IncidenteItem;
use App\Models\Maquina;
use App\Models\Protecao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Resposta automática. Só existem três ações, todas com volta: isolar, bloquear IP e corrigir item da lista.
 * A IA escolhe entre elas; nunca escreve comando nem escolhe o alvo.
 */
class Resposta
{
    public const PADRAO = ['ransomware' => 'avisar', 'desligar' => false, 'bloquear' => false, 'corrigir' => false, 'ia' => false];

    public function __construct(private Notificador $avisos) {}

    public static function opcoes(Cliente $c): ?array
    {
        return $c->protecao ? $c->protecao + self::PADRAO : null;
    }

    // ---- agir

    /** Devolve a ação criada, ou null quando não pode ou já existe. */
    public function agir(string $tipo, Maquina|Dispositivo $alvo, string $valor, string $motivo, string $origem, ?Incidente $i = null, ?User $autor = null): ?Protecao
    {
        $campo = [$alvo instanceof Maquina ? 'maquina_id' : 'dispositivo_id' => $alvo->id];
        // App antigo não conhece estas ações: espera ele se atualizar.
        $quem = $alvo instanceof Maquina ? $alvo : $alvo->maquina;
        if (! $quem || version_compare($quem->versao_app, '1.4.0', '<')) {
            return null;
        }
        if (Protecao::where($campo)->where('tipo', $tipo)->where('valor', $valor)->whereIn('estado', [...Protecao::VALENDO, 'desfazendo'])->exists()) {
            return null;
        }
        if ($origem !== 'tecnico') {
            // Alguém já voltou esta ação há pouco: o sistema não insiste.
            if (Protecao::where($campo)->where('tipo', $tipo)->where('valor', $valor)->where('estado', 'desfeita')->whereNotNull('decidido_por')->where('decidido_em', '>', now()->subHours($tipo === 'corrigir' ? 24 * 365 : 24))->exists()) {
                return null;
            }
            $lim = ['isolar' => 'isolamentos_por_hora', 'bloquear_ip' => 'bloqueios_por_hora'][$tipo] ?? null;
            if ($lim && $origem !== 'app' && Protecao::where('cliente_id', $alvo->cliente_id)->where('tipo', $tipo)->where('created_at', '>', now()->subHour())->count() >= config("protecao.$lim")) {
                Log::warning("Resposta automática no limite: $tipo, cliente {$alvo->cliente_id}");

                return null;
            }
        }
        $p = Protecao::create($campo + [
            'cliente_id' => $alvo->cliente_id, 'incidente_id' => $i?->id, 'tipo' => $tipo, 'valor' => $valor, 'motivo' => mb_substr($motivo, 0, 500), 'origem' => $origem,
            'estado' => $origem === 'app' ? 'ativa' : 'aplicando', 'expira_em' => $tipo === 'bloquear_ip' && $origem !== 'tecnico' ? now()->addHours(config('protecao.horas_bloqueio')) : null,
            // Quem pediu na mão já decidiu manter.
            'decidido_por' => $autor?->id, 'decidido_em' => $autor ? now() : null,
        ]);
        $this->mandar($p, true);
        Auditoria::registrar('Proteção: '.$p->nome(), $alvo->cliente->nome.' / '.$alvo->titulo(), ['origem' => $origem, 'motivo' => $p->motivo], $autor ? null : 'Resposta automática');
        if (! $autor) {
            $this->avisos->protecao($p);
        }

        return $p;
    }

    /** Isolamento e bloqueio na máquina vão no contato normal do app; o resto é comando. */
    private function mandar(Protecao $p, bool $aplicar): void
    {
        $c = match (true) {
            $p->dispositivo_id && $p->tipo === 'bloquear_ip' => [$aplicar ? 'mikrotik_bloquear_ip' : 'mikrotik_liberar_ip', ['ip' => $p->valor]],
            $p->dispositivo_id && $p->tipo === 'corrigir' => [$aplicar ? 'mikrotik_corrigir' : 'mikrotik_voltar', ['codigo' => $p->valor] + ($aplicar ? [] : ['anterior' => (string) $p->anterior])],
            $p->maquina_id && $p->tipo === 'corrigir' => [$aplicar ? 'fraqueza_corrigir' : 'fraqueza_voltar', ['codigo' => $p->valor] + ($aplicar ? [] : ['anterior' => (string) $p->anterior])],
            default => null,
        };
        if ($c) {
            $k = Comando::create(['maquina_id' => $p->maquina_id ?? $p->dispositivo->maquina_id, 'dispositivo_id' => $p->dispositivo_id, 'user_id' => auth()->id(), 'tipo' => $c[0], 'parametros' => $c[1]]);
            $p->update(['comando_id' => $k->id]);
        }
    }

    public function voltar(Protecao $p, ?User $u): void
    {
        abort_unless(in_array($p->estado, Protecao::VALENDO, true), 422, 'Esta ação já foi decidida.');
        $p->update(['estado' => 'desfazendo', 'erro' => null, 'expira_em' => null, 'decidido_por' => $u?->id, 'decidido_em' => now()]);
        $this->mandar($p, false);
        Auditoria::registrar('Proteção desfeita: '.$p->nome(), $p->cliente->nome.' / '.$p->alvo()?->titulo(), [], $u ? null : 'Prazo vencido');
    }

    public function manter(Protecao $p, User $u): void
    {
        abort_unless(in_array($p->estado, ['aplicando', 'ativa'], true), 422, 'Esta ação já foi decidida.');
        $p->update(['estado' => $p->estado === 'ativa' ? 'mantida' : 'aplicando', 'expira_em' => null, 'decidido_por' => $u->id, 'decidido_em' => now()]);
        Auditoria::registrar('Proteção mantida: '.$p->nome(), $p->cliente->nome.' / '.$p->alvo()?->titulo());
    }

    // ---- conversa com o app

    public function configuracao(Maquina $m): ?array
    {
        $o = self::opcoes($m->cliente);
        $l = Protecao::where('maquina_id', $m->id)->whereIn('tipo', ['isolar', 'bloquear_ip'])->whereIn('estado', Protecao::VALENDO)->get();
        // Sem a proteção ligada, uma ação feita na mão pelo técnico ainda vale.
        $volta = Protecao::where('maquina_id', $m->id)->whereIn('tipo', ['isolar', 'bloquear_ip'])->where('estado', 'desfazendo')->exists();
        if (! $o && $l->isEmpty() && ! $volta) {
            return null;
        }

        return [
            'ransomware' => ! $o ? '' : ($m->nunca_isolar ? 'avisar' : $o['ransomware']), 'desligar' => $o && ! $m->nunca_isolar && $o['ransomware'] === 'isolar' && $o['desligar'], 'isolar' => $l->contains('tipo', 'isolar'),
            'bloqueios' => $l->where('tipo', 'bloquear_ip')->pluck('valor')->unique()->sort()->values()->all(), 'pastas' => $m->pastas_protegidas ?? [],
        ];
    }

    public function receber(Maquina $m, ?array $e): void
    {
        if (! $e) {
            return;
        }
        $m->forceFill(['protecao_estado' => $e])->save();
        $iso = Protecao::where('maquina_id', $m->id)->where('tipo', 'isolar')->whereIn('estado', [...Protecao::VALENDO, 'desfazendo'])->latest('id')->first();
        if ($e['liberada'] ?? false) {
            $iso?->update(['estado' => 'desfeita', 'erro' => 'Liberada no próprio computador.', 'decidido_em' => $iso->decidido_em ?? now()]);
        } elseif ($e['isolada']) {
            if (! $iso && ($e['local'] ?? false)) {
                $this->agir('isolar', $m, '', 'Sinal de ransomware: '.($e['motivo'] ?? ''), 'app', Incidente::where('maquina_id', $m->id)->whereNull('resolvido_em')->where('tipo', 'ransomware')->first());
            } elseif ($iso?->estado === 'aplicando') {
                $iso->update(['estado' => $iso->decidido_em ? 'mantida' : 'ativa', 'erro' => null]);
            }
        } elseif ($iso?->estado === 'desfazendo') {
            $iso->update(['estado' => 'desfeita', 'erro' => null]);
        } elseif ($iso && ! empty($e['erro'])) {
            $iso->update(['erro' => $e['erro']]);
        }
        foreach (Protecao::where('maquina_id', $m->id)->where('tipo', 'bloquear_ip')->whereIn('estado', ['aplicando', 'desfazendo'])->get() as $p) {
            $tem = in_array($p->valor, $e['bloqueios'] ?? [], true);
            if ($p->estado === 'aplicando') {
                // Se não entrou em dois minutos, o app recusou ou não conseguiu.
                $p->update($tem ? ['estado' => $p->decidido_em ? 'mantida' : 'ativa', 'erro' => null] : ($p->created_at->lt(now()->subMinutes(5)) ? ['estado' => 'falhou', 'erro' => $e['erro'] ?? 'O app não aplicou.'] : []));
            } elseif (! $tem) {
                $p->update(['estado' => 'desfeita']);
            }
        }
        $this->fraquezas($m, $e['fraquezas'] ?? []);
    }

    public function resultado(Comando $c, ?string $anterior): void
    {
        $p = Protecao::where('comando_id', $c->id)->first();
        if (! $p) {
            return;
        }
        $ok = $c->estado === 'ok';
        if ($p->estado === 'aplicando') {
            $p->update($ok ? ['estado' => $p->decidido_em ? 'mantida' : 'ativa', 'anterior' => $anterior, 'erro' => null] : ['estado' => 'falhou', 'erro' => $c->resultado]);
        } elseif ($p->estado === 'desfazendo') {
            // Não voltou: continua valendo e o botão reaparece.
            $p->update($ok ? ['estado' => 'desfeita', 'erro' => null] : ['estado' => 'ativa', 'erro' => 'Não voltou: '.$c->resultado]);
        }
    }

    // ---- ataques

    /** IPs que nunca são bloqueados: rede do próprio cliente, equipe e lista das configurações. */
    public function intocavel(Cliente $c, string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP) || IpUtils::checkIp($ip, ['127.0.0.0/8', '::1', '0.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', 'fe80::/10'])) {
            return true;
        }
        $lista = Ajuste::lista('prot_nunca');
        if ($lista && IpUtils::checkIp($ip, $lista)) {
            return true;
        }

        return Maquina::where('cliente_id', $c->id)->where('ip_publico', $ip)->exists()
            || Dispositivo::where('cliente_id', $c->id)->where('ip', $ip)->exists()
            || DB::table('auditoria')->whereNotNull('user_id')->where('ip', $ip)->where('criado_em', '>', now()->subDays(30))->exists();
    }

    /** Bloqueia na máquina atacada e, se vier da internet, nos MikroTik do cliente. */
    public function bloquearIp(Cliente $c, Maquina|Dispositivo|null $alvo, string $ip, string $motivo, string $origem, ?Incidente $i = null, ?User $u = null): int
    {
        if ($this->intocavel($c, $ip)) {
            return 0;
        }
        $l = $alvo instanceof Maquina ? [$alvo] : [];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            array_push($l, ...$c->hasMany(Dispositivo::class)->where('integracao', 'routeros')->where('permite_acoes', true)->whereNotNull('maquina_id')->get()->all());
        }
        $n = 0;
        foreach ($l as $x) {
            $n += (int) (bool) $this->agir('bloquear_ip', $x, $ip, $motivo, $origem, $i, $u);
        }

        return $n;
    }

    public function ataqueDeSenha(Cliente $c, Maquina|Dispositivo|Cliente $alvo, ?string $ip, string $motivo, ?Incidente $i): void
    {
        if ($ip && (self::opcoes($c)['bloquear'] ?? false)) {
            $this->bloquearIp($c, $alvo instanceof Cliente ? null : $alvo, $ip, $motivo, 'regra', $i);
        }
    }

    /** Correções automáticas de vulnerabilidade, só as da lista marcadas como seguras. */
    public function corrigir(Maquina|Dispositivo $alvo, array $codigos): void
    {
        if (! (self::opcoes($alvo->cliente)['corrigir'] ?? false) || ($alvo instanceof Dispositivo && (! $alvo->permite_acoes || $alvo->integracao !== 'routeros'))) {
            return;
        }
        foreach ($codigos as $k) {
            if (config("protecao.correcoes.$k.auto") && ! Protecao::where($alvo instanceof Maquina ? 'maquina_id' : 'dispositivo_id', $alvo->id)->where('tipo', 'corrigir')->where('valor', $k)->where('estado', 'falhou')->where('created_at', '>', now()->subWeek())->exists()) {
                $this->agir('corrigir', $alvo, $k, 'Vulnerabilidade encontrada na análise da configuração.', 'regra');
            }
        }
    }

    private function fraquezas(Maquina $m, array $l): void
    {
        if ($fracos = array_column(array_filter($l, fn ($x) => $x['fraco']), 'codigo')) {
            $this->corrigir($m, $fracos);
        }
    }

    // ---- IA

    /** Incidentes de segurança novos: a IA escolhe entre as ações permitidas para aquele alvo. */
    public function analisarNovos(Ia $ia): int
    {
        if (! $ia->ligada()) {
            return 0;
        }
        $hoje = IncidenteItem::where('tipo', 'ia')->whereNull('user_id')->where('created_at', '>=', today())->count();
        $n = 0;
        $l = Incidente::with('cliente', 'maquina', 'dispositivo')->where('categoria', 'seguranca')->whereIn('severidade', ['critica', 'alta'])->whereNull('resolvido_em')->whereNull('ia_decidiu_em')
            ->where('aberto_em', '>=', now()->subMinutes(30))->orderBy('id')->limit(5)->get();
        foreach ($l as $i) {
            $o = $i->cliente ? self::opcoes($i->cliente) : null;
            if (! ($o['ia'] ?? false) || $hoje + $n >= (int) Ajuste::ler('ia_limite')) {
                continue;
            }
            $i->forceFill(['ia_decidiu_em' => now()])->save();
            $n++;
            $ip = $this->ipDo($i);
            $pode = ['nenhuma'];
            if ($ip && $o['bloquear'] && ! $this->intocavel($i->cliente, $ip)) {
                $pode[] = 'bloquear_ip';
            }
            if ($i->maquina && $o['ransomware'] === 'isolar' && ! $i->maquina->nunca_isolar) {
                $pode[] = 'isolar';
            }
            try {
                $r = $ia->decidir($i, $pode, $ip);
            } catch (Throwable $e) {
                $i->itens()->create(['tipo' => 'ia', 'texto' => 'A IA não conseguiu avaliar: '.mb_substr($e->getMessage(), 0, 200)]);

                continue;
            }
            $feito = null;
            if ($r['certeza'] >= config('protecao.ia_certeza')) {
                $feito = match ($r['acao']) {
                    'bloquear_ip' => $this->bloquearIp($i->cliente, $i->maquina ?? $i->dispositivo, $ip, 'IA: '.$r['motivo'], 'ia', $i) > 0,
                    'isolar' => (bool) $this->agir('isolar', $i->maquina, '', 'IA: '.$r['motivo'], 'ia', $i),
                    default => null,
                };
            }
            $nome = ['nenhuma' => 'nenhuma ação', 'bloquear_ip' => "bloquear o IP $ip", 'isolar' => 'isolar o computador'][$r['acao']];
            $i->itens()->create(['tipo' => 'ia', 'texto' => "Avaliação da IA: $nome (certeza de {$r['certeza']}%).\n{$r['motivo']}\n".($feito ? 'Aplicado automaticamente. Decida em Proteção.' : ($r['acao'] === 'nenhuma' ? 'Nada foi alterado.' : 'Não foi aplicado: certeza baixa, limite ou ação já existente.'))]);
        }

        return $n;
    }

    private function ipDo(Incidente $i): ?string
    {
        return preg_match('/\b(\d{1,3}(?:\.\d{1,3}){3})\b/', $i->titulo, $m) && filter_var($m[1], FILTER_VALIDATE_IP) ? $m[1] : null;
    }

    // ---- rotina de cada minuto

    public function rotina(): void
    {
        foreach (Protecao::where('estado', 'ativa')->where('expira_em', '<=', now())->limit(100)->get() as $p) {
            $this->voltar($p, null);
        }
        // Comando que venceu sem resposta.
        foreach (Protecao::whereIn('estado', ['aplicando', 'desfazendo'])->whereNotNull('comando_id')->limit(200)->get() as $p) {
            if ($c = Comando::where('id', $p->comando_id)->where('estado', 'erro')->first()) {
                $this->resultado($c, null);
            }
        }
    }
}

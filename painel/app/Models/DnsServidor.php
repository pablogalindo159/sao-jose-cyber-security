<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DnsServidor extends Model
{
    public const VERSAO_APP = '1.2.0';

    public const VERSAO_APP_PC = '1.11.0';

    public const MODOS = ['pc' => 'Em cada PC', 'mikrotik' => 'MikroTik', 'pfsense' => 'pfSense', 'opnsense' => 'OPNsense', 'porteiro' => 'PC porteiro'];

    protected $attributes = ['modo' => 'porteiro'];

    protected $table = 'dns_servidores';

    protected $guarded = ['id'];

    protected $casts = ['ativo' => 'boolean', 'acima' => 'array', 'internos' => 'array', 'estado' => 'array', 'estado_em' => 'datetime', 'lido_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function roteador(): bool
    {
        return in_array($this->modo, ['mikrotik', 'pfsense', 'opnsense'], true);
    }

    public function porPc(): bool
    {
        return $this->modo === 'pc';
    }

    /** Onde o bloqueio acontece. */
    public function local(): string
    {
        return $this->maquina?->titulo() ?? self::MODOS[$this->modo].($this->unidade ? ' ('.$this->unidade->nome.')' : '');
    }

    /** Endereço da lista para o roteador. */
    public function endereco(): string
    {
        return rtrim(config('app.url'), '/')."/api/v1/bloqueio/{$this->token}.txt";
    }

    public function grupos(): HasMany
    {
        return $this->hasMany(DnsGrupo::class, 'servidor_id')->orderBy('id');
    }

    /** [classe da etiqueta, texto, explicação] */
    public function situacao(): array
    {
        if ($this->roteador()) {
            return match (true) {
                ! $this->ativo => ['', 'Desligado', null],
                ! $this->lido_em => ['media', 'Falta ligar no roteador', 'O roteador ainda não leu a lista. Siga o passo a passo abaixo.'],
                // O RouterOS não informa de quanto em quanto tempo relê: não dá para cobrar.
                $this->modo !== 'mikrotik' && $this->lido_em->lt(now()->subDays(8)) => ['offline', 'Sem leitura', 'O roteador não lê a lista desde '.$this->lido_em->format('d/m/Y').'. Confira a atualização automática nele.'],
                default => ['online', 'Lista lida', null],
            };
        }
        if ($this->porPc()) {
            $l = $this->grupos->flatMap->maquinas->map(fn ($m) => self::noPc($m)[0]);

            return match (true) {
                ! $this->ativo => ['', 'Desligado', null],
                $l->isEmpty() => ['media', 'Escolha os PCs', 'Nenhum computador escolhido ainda. Abra o grupo e marque os que terão bloqueio.'],
                $l->contains('offline') => ['offline', 'PC com problema', null],
                $l->contains('online') => ['online', $l->filter(fn ($x) => $x === 'online')->count().' de '.$l->count().' PCs', null],
                default => ['media', 'Ligando', null],
            };
        }
        $m = $this->maquina;

        return match (true) {
            ! $this->ativo => ['', 'Desligado', null],
            (bool) $m->desvinculada_em => ['offline', 'Sem máquina', 'O app foi removido deste computador. Mude o DNS da rede ou reinstale o app.'],
            ! $m->online() => ['offline', 'Sem contato', 'A máquina não responde. Se ela estiver desligada, a rede está usando o DNS reserva.'],
            version_compare($m->versao_app, self::VERSAO_APP, '<') => ['media', 'Atualizando o app', 'O app desta máquina vai se atualizar sozinho em alguns minutos.'],
            ! $this->estado_em || $this->estado_em->lt(now()->subMinutes(config('sj.minutos_offline'))) => ['media', 'Ligando', 'O app recebe a configuração em até dois minutos.'],
            ! ($this->estado['ok'] ?? false) => ['offline', 'Com problema', $this->estado['erro'] ?? 'Erro não informado.'],
            default => ['online', 'Funcionando', null],
        };
    }

    /** Situação de um computador no modo "em cada PC": [classe, texto, explicação]. */
    public static function noPc(Maquina $m): array
    {
        return match (true) {
            version_compare($m->versao_app, self::VERSAO_APP_PC, '<') => ['media', 'Atualizando o app', 'O app precisa da versão '.self::VERSAO_APP_PC.'.'],
            ! $m->online() => ['', 'Desligado', 'O bloqueio continua valendo neste computador quando ele ligar.'],
            ! $m->dns_estado_em || $m->dns_estado_em->lt(now()->subMinutes(config('sj.minutos_offline'))) => ['media', 'Ligando', null],
            ! ($m->dns_estado['ok'] ?? false) => ['offline', 'Com problema', $m->dns_estado['erro'] ?? 'Erro não informado.'],
            default => ['online', 'Bloqueando', null],
        };
    }

    public function ip(): ?string
    {
        return $this->estado['enderecos'][0] ?? null;
    }
}

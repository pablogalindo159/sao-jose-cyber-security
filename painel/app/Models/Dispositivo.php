<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dispositivo extends Model
{
    /** tipo => [nome, ícone, severidade quando cai] */
    public const TIPOS = [
        'mikrotik' => ['MikroTik', 'router', 'critica'],
        'opnsense' => ['OPNsense', 'shield', 'critica'],
        'pfsense' => ['pfSense', 'shield', 'critica'],
        'vpn' => ['VPN', 'vpn', 'alta'],
        'link' => ['Link de internet', 'globe', 'critica'],
        'switch' => ['Switch', 'net', 'alta'],
        'wifi' => ['Ponto de acesso Wi-Fi', 'wifi', 'media'],
        'cftv' => ['DVR / CFTV', 'cam', 'media'],
        'site' => ['Site / certificado', 'globe', 'alta'],
        'camera' => ['Câmera IP', 'cam', 'baixa'],
        'impressora' => ['Impressora', 'print', 'baixa'],
        'nobreak' => ['Nobreak', 'bolt', 'alta'],
        'outro' => ['Outro', 'server', 'media'],
    ];

    /** Roteadores e firewalls. */
    public const BORDA = ['mikrotik', 'opnsense', 'pfsense'];

    /** Se um destes cai, a unidade inteira aparece fora. */
    public const DERRUBA = [...self::BORDA, 'link'];

    /** Têm cópia da configuração e análise de falhas. */
    public const COPIA = ['routeros', 'opnsense', 'pfsense'];

    public const FALHAS = 3;

    /** integração => [nome, tipos que podem usar] */
    public const INTEGRACOES = [
        'routeros' => ['MikroTik (API do RouterOS)', ['mikrotik']],
        'opnsense' => ['OPNsense (API)', ['opnsense']],
        'pfsense' => ['pfSense (chave só de leitura)', ['pfsense']],
        'snmp' => ['SNMP v2c', ['mikrotik', 'opnsense', 'pfsense', 'switch', 'wifi', 'impressora', 'link', 'nobreak', 'outro']],
        'dahua' => ['Intelbras / Dahua', ['cftv', 'camera']],
        'hikvision' => ['Hikvision', ['cftv', 'camera']],
        'site' => ['Site e certificado', ['site']],
    ];

    protected $guarded = ['id'];

    protected $hidden = ['direto_hash', 'int_usuario', 'int_senha', 'zbx_comunidade'];

    protected function casts(): array
    {
        return [
            'verificado_em' => 'datetime', 'respondeu_em' => 'datetime', 'dados_em' => 'datetime', 'dados_app_em' => 'datetime', 'direto_em' => 'datetime', 'direto_desde' => 'datetime', 'direto_cont' => 'array', 'copia_completa' => 'boolean', 'foto_em' => 'datetime', 'dados' => 'array',
            'link_desde' => 'datetime', 'link_vel' => 'array', 'int_tls' => 'boolean', 'permite_acoes' => 'boolean', 'fazer_backup' => 'boolean', 'backup_em' => 'datetime', 'vigiados' => 'array', 'balanceamento' => 'array', 'contadores' => 'array', 'int_usuario' => 'encrypted', 'int_senha' => 'encrypted', 'zbx_comunidade' => 'encrypted',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function incidentes(): HasMany
    {
        return $this->hasMany(Incidente::class);
    }

    public function scopeEmUso(Builder $q): void
    {
        $q->whereHas('cliente', fn ($c) => $c->where('ativo', true));
    }

    public function titulo(): string
    {
        return $this->nome;
    }

    public function link(): string
    {
        return '/dispositivos/'.$this->id;
    }

    /** Sem leitura recente não é "offline": o problema pode ser só no verificador. */
    /** Passou da hora do próximo envio direto, com uma folga. */
    public function diretoAtrasado(): bool
    {
        return ! $this->direto_em || $this->direto_em->lt(now()->subSeconds(($this->direto_min ?: 1) * 60 + 90));
    }

    public function situacao(): string
    {
        return match (true) {
            ! $this->verificado_em || $this->verificado_em->lte(now()->subMinutes(max(config('sj.minutos_offline'), $this->direto_hash && $this->direto_min > 1 ? $this->direto_min + 2 : 0))) => 'sem dados',
            $this->falhas >= self::FALHAS => 'offline',
            default => 'online',
        };
    }
}

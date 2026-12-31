<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Comando extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['parametros'];

    protected $casts = ['parametros' => 'encrypted:array'];

    public const NOMES = [
        'mikrotik_reiniciar' => 'Reiniciar MikroTik', 'mikrotik_ligar_interface' => 'Ligar interface', 'mikrotik_desligar_interface' => 'Desligar interface',
        'mikrotik_criar_peer' => 'Criar peer WireGuard', 'mikrotik_remover_peer' => 'Remover peer WireGuard', 'backup' => 'Copiar configuração',
        'opnsense_reiniciar_servico' => 'Reiniciar serviço', 'opnsense_reiniciar' => 'Reiniciar OPNsense', 'servico_reiniciar' => 'Reiniciar serviço',
        'mikrotik_bloquear_ip' => 'Bloquear IP', 'mikrotik_liberar_ip' => 'Liberar IP', 'mikrotik_corrigir' => 'Corrigir vulnerabilidade', 'mikrotik_voltar' => 'Desfazer correção', 'fraqueza_corrigir' => 'Corrigir vulnerabilidade', 'fraqueza_voltar' => 'Desfazer correção',
        'foto' => 'Imagem da câmera', 'rustdesk_senha' => 'Senha de acesso remoto',
    ];

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
